using System.IO.Compression;
using System.Linq.Expressions;
using ExistingDb.Api.Authorization;
using ExistingDb.Api.Contracts.Common;
using ExistingDb.Api.Contracts.Images;
using ExistingDb.Api.Data;
using ExistingDb.Api.Data.MainDb;
using ExistingDb.Api.Images;
using ExistingDb.Api.Services.Materials;
using Microsoft.AspNetCore.Authorization;
using Microsoft.AspNetCore.Mvc;
using Microsoft.EntityFrameworkCore;

namespace ExistingDb.Api.Controllers;

[ApiController]
[Authorize]
[Route("api/material-images")]
public sealed class MaterialImagesController(
    MainDbContext mainDbContext,
    IImageSettingsService imageSettingsService,
    IImageStorageService imageStorageService) : ControllerBase
{
    private static readonly TimeSpan OrphanDiskScanTtl = TimeSpan.FromMinutes(4);
    private static string? _orphanScanImagesDir;
    private static DateTimeOffset _orphanScanCachedAt = DateTimeOffset.MinValue;
    private static List<OrphanDiskFileRow> _orphanScanRows = [];

    [HttpGet("settings")]
    [RequirePermission("materials.update")]
    public async Task<ActionResult<ImageSettingsResponse>> GetSettings(CancellationToken cancellationToken)
    {
        var settings = await imageSettingsService.GetAsync(cancellationToken);
        return Ok(new ImageSettingsResponse(settings.ImagesDirectory));
    }

    [HttpPut("settings")]
    [RequirePermission("materials.update")]
    public async Task<IActionResult> UpdateSettings(ImageSettingsRequest request, CancellationToken cancellationToken)
    {
        if (string.IsNullOrWhiteSpace(request.ImagesDirectory))
        {
            return BadRequest(new { message = "Images directory is required." });
        }

        await imageSettingsService.UpdateAsync(
            new ImageStorageSettings(request.ImagesDirectory.Trim()),
            cancellationToken);

        return NoContent();
    }

    [HttpGet]
    [RequirePermission("materials.read")]
    public async Task<ActionResult<PagedResponse<MaterialImageResponse>>> GetImages(
        [FromQuery] bool? linked = null,
        [FromQuery] Guid? materialGuid = null,
        [FromQuery] int page = 1,
        [FromQuery] int pageSize = 50,
        CancellationToken cancellationToken = default)
    {
        page = Math.Max(1, page);
        pageSize = Math.Clamp(pageSize, 1, 200);

        var query = BuildImageQuery(linked, materialGuid);

        var totalCount = await query.CountAsync(cancellationToken);
        var images = await query
            .OrderBy(image => image.Name)
            .Skip((page - 1) * pageSize)
            .Take(pageSize)
            .ToListAsync(cancellationToken);

        var linkedMaterialByImage = await GetLinkedMaterialByImageAsync(images, cancellationToken);
        var settings = await imageSettingsService.GetAsync(cancellationToken);
        var responseItems = images
            .Select(image => ToResponse(
                image,
                linkedMaterialByImage.GetValueOrDefault(image.Guid),
                settings))
            .ToArray();

        return Ok(new PagedResponse<MaterialImageResponse>(responseItems, page, pageSize, totalCount));
    }

    [HttpGet("lookup")]
    [RequirePermission("materials.read")]
    public async Task<ActionResult<MaterialImageLookupResponse>> LookupByFileName(
        [FromQuery] string fileName,
        CancellationToken cancellationToken)
    {
        fileName = Path.GetFileName(fileName.Trim());
        if (fileName is "")
        {
            return BadRequest(new { message = "fileName is required." });
        }

        var settings = await imageSettingsService.GetAsync(cancellationToken);
        var candidates = await mainDbContext.MaterialImages
            .AsNoTracking()
            .Where(image => image.Name != null && image.Name.Contains(fileName))
            .ToListAsync(cancellationToken);

        var image = candidates
            .FirstOrDefault(candidate =>
                string.Equals(ExtractFileName(candidate.Name), fileName, StringComparison.OrdinalIgnoreCase));

        var dbByFileName = image is null
            ? new Dictionary<string, MaterialImageRecord>(StringComparer.OrdinalIgnoreCase)
            : new Dictionary<string, MaterialImageRecord>(StringComparer.OrdinalIgnoreCase)
            {
                [fileName] = image
            };

        var batchItem = await LookupFileOnAmineAsync(
            fileName,
            settings.ImagesDirectory,
            dbByFileName,
            cancellationToken);
        if (!batchItem.Found)
        {
            return NotFound();
        }

        return Ok(new MaterialImageLookupResponse(
            batchItem.Id,
            batchItem.FileName,
            batchItem.SizeBytes,
            batchItem.Sha256,
            batchItem.FileExistsOnDisk));
    }

    [HttpPost("lookup-batch")]
    [RequirePermission("materials.read")]
    public async Task<ActionResult<MaterialImageLookupBatchResponse>> LookupBatch(
        [FromBody] MaterialImageLookupBatchRequest request,
        CancellationToken cancellationToken)
    {
        var items = (request.Items ?? [])
            .Where(item => !string.IsNullOrWhiteSpace(item.FileName))
            .Take(50)
            .ToArray();
        if (items.Length == 0)
        {
            return BadRequest(new { message = "At least one fileName is required." });
        }

        var settings = await imageSettingsService.GetAsync(cancellationToken);
        var requestByFile = items
            .Select(item => new
            {
                FileName = Path.GetFileName(item.FileName.Trim()),
                Item = item,
            })
            .Where(entry => entry.FileName is not "")
            .GroupBy(entry => entry.FileName, StringComparer.OrdinalIgnoreCase)
            .ToDictionary(group => group.Key, group => group.First().Item, StringComparer.OrdinalIgnoreCase);

        var requestedNames = requestByFile.Keys.ToArray();
        var dbByFile = await LoadDbImagesByFileNamesAsync(requestedNames, cancellationToken);
        var responsesByFile = new Dictionary<string, MaterialImageLookupBatchItemResponse>(StringComparer.OrdinalIgnoreCase);

        foreach (var fileName in requestedNames)
        {
            var dbByFileName = dbByFile.TryGetValue(fileName, out var image)
                ? new Dictionary<string, MaterialImageRecord>(StringComparer.OrdinalIgnoreCase)
                {
                    [fileName] = image,
                }
                : new Dictionary<string, MaterialImageRecord>(StringComparer.OrdinalIgnoreCase);

            responsesByFile[fileName] = await LookupFileOnAmineAsync(
                fileName,
                settings.ImagesDirectory,
                dbByFileName,
                cancellationToken);
        }

        var imageGuids = responsesByFile.Values
            .Where(response => response.Id is Guid id && id != Guid.Empty)
            .Select(response => response.Id!.Value)
            .Distinct()
            .ToArray();
        var materialByImage = await GetLinkedMaterialDetailsByImageAsync(imageGuids, cancellationToken);

        var responses = new List<MaterialImageLookupBatchItemResponse>(items.Length);
        foreach (var item in items)
        {
            var fileName = Path.GetFileName(item.FileName.Trim());
            if (fileName is "")
            {
                continue;
            }

            if (!responsesByFile.TryGetValue(fileName, out var baseResponse))
            {
                responses.Add(new MaterialImageLookupBatchItemResponse(fileName, null, 0, string.Empty, false, false));
                continue;
            }

            if (baseResponse.Id is Guid imageGuid && materialByImage.TryGetValue(imageGuid, out var link))
            {
                responses.Add(baseResponse with
                {
                    MaterialGuid = link.MaterialGuid,
                    MaterialName = link.MaterialName,
                    MaterialCode = link.MaterialCode,
                });
                continue;
            }

            responses.Add(baseResponse);
        }

        return Ok(new MaterialImageLookupBatchResponse(responses));
    }

    [HttpGet("link-files")]
    [RequirePermission("materials.read")]
    public async Task<ActionResult<PagedResponse<MaterialImageLinkFileResponse>>> GetLinkFiles(
        [FromQuery] bool? linked = null,
        [FromQuery] string? materialSearch = null,
        [FromQuery] int page = 1,
        [FromQuery] int pageSize = 24,
        CancellationToken cancellationToken = default)
    {
        page = Math.Max(1, page);
        pageSize = Math.Clamp(pageSize, 6, 200);

        var query = BuildImageQuery(linked, null);
        var searchTokens = SplitSearchTokens(materialSearch);
        foreach (var token in searchTokens)
        {
            var term = token;
            query = query.Where(image =>
                mainDbContext.Materials.Any(material =>
                    material.PictureGuid == image.Guid &&
                    ((material.Name != null && material.Name.Contains(term)) ||
                     (material.Code != null && material.Code.Contains(term)))));
        }

        var totalCount = await query.CountAsync(cancellationToken);
        var images = await query
            .OrderBy(image => image.Name)
            .Skip((page - 1) * pageSize)
            .Take(pageSize)
            .ToListAsync(cancellationToken);

        var materialByImage = await GetLinkedMaterialDetailsByImageAsync(
            images.Select(image => image.Guid).ToArray(),
            cancellationToken);

        var items = images
            .Select(image =>
            {
                var fileName = ExtractFileName(image.Name) ?? string.Empty;
                materialByImage.TryGetValue(image.Guid, out var link);
                return new MaterialImageLinkFileResponse(
                    image.Guid,
                    fileName,
                    link is not null,
                    link?.MaterialGuid,
                    link?.MaterialName,
                    link?.MaterialCode);
            })
            .ToArray();

        return Ok(new PagedResponse<MaterialImageLinkFileResponse>(items, page, pageSize, totalCount));
    }

    [HttpGet("registry-index")]
    [RequirePermission("materials.read")]
    public async Task<ActionResult> GetRegistryIndex(CancellationToken cancellationToken)
    {
        var rows = await mainDbContext.MaterialImages
            .AsNoTracking()
            .Select(image => new { image.Guid, image.Name })
            .ToListAsync(cancellationToken);

        var fileNames = new List<string>(rows.Count);
        var guids = new List<Guid>(rows.Count);
        foreach (var row in rows)
        {
            var fileName = ExtractFileName(row.Name);
            if (!string.IsNullOrWhiteSpace(fileName))
            {
                fileNames.Add(fileName);
            }

            if (row.Guid != Guid.Empty)
            {
                guids.Add(row.Guid);
            }
        }

        return Ok(new
        {
            ok = true,
            count = fileNames.Count,
            fileNames,
            guids = guids.Select(guid => guid.ToString()).ToArray(),
        });
    }

    [HttpGet("orphan-disk-files")]
    [RequirePermission("materials.read")]
    public async Task<ActionResult> GetOrphanDiskFiles(
        [FromQuery] int offset = 0,
        [FromQuery] int limit = 80,
        CancellationToken cancellationToken = default)
    {
        offset = Math.Max(0, offset);
        limit = Math.Clamp(limit, 1, 100);

        var settings = await imageSettingsService.GetAsync(cancellationToken);
        var imagesDir = settings.ImagesDirectory;
        if (string.IsNullOrWhiteSpace(imagesDir) || !Directory.Exists(imagesDir))
        {
            return Ok(new
            {
                ok = true,
                items = Array.Empty<object>(),
                total = 0,
                offset,
                done = true,
                message = "Images directory is missing or empty.",
            });
        }

        var registered = await LoadRegisteredFileNamesSetAsync(cancellationToken);
        var (orphans, scannedAt) = await GetOrphanDiskScanCacheAsync(imagesDir, registered, cancellationToken);

        var slice = orphans.Skip(offset).Take(limit).ToList();
        var nextOffset = offset + slice.Count;
        var items = slice.Select(row => new
        {
            fileName = row.FileName,
            sizeBytes = row.SizeBytes,
        }).ToList();

        return Ok(new
        {
            ok = true,
            items,
            total = orphans.Count,
            offset = nextOffset,
            done = nextOffset >= orphans.Count,
            scannedAt,
        });
    }

    [HttpPost("purge-orphan-disk-files")]
    [RequirePermission("materials.update")]
    public async Task<IActionResult> PurgeOrphanDiskFiles(
        [FromBody] PurgeOrphanDiskFilesRequest request,
        CancellationToken cancellationToken)
    {
        var fileNames = (request.FileNames ?? [])
            .Select(name => Path.GetFileName(name?.Trim() ?? string.Empty))
            .Where(name => name is not "" && !name.Contains("..", StringComparison.Ordinal))
            .Distinct(StringComparer.OrdinalIgnoreCase)
            .ToList();

        if (fileNames.Count == 0)
        {
            return BadRequest(new { ok = false, message = "fileNames is required." });
        }

        var registered = await LoadRegisteredFileNamesSetAsync(cancellationToken);
        var settings = await imageSettingsService.GetAsync(cancellationToken);

        var deleted = new List<string>();
        var skipped = new List<string>();

        foreach (var fileName in fileNames)
        {
            if (registered.Contains(fileName))
            {
                skipped.Add(fileName);
                continue;
            }

            if (request.DryRun)
            {
                deleted.Add(fileName);
                continue;
            }

            var imagePath = Path.GetFullPath(Path.Combine(settings.ImagesDirectory, fileName));
            if (System.IO.File.Exists(imagePath))
            {
                imageStorageService.DeleteFile(imagePath);
            }

            var thumbDir = Path.Combine(settings.ImagesDirectory, "thumbnails");
            var thumbPath = Path.GetFullPath(Path.Combine(thumbDir, fileName));
            if (System.IO.File.Exists(thumbPath))
            {
                imageStorageService.DeleteFile(thumbPath);
            }

            deleted.Add(fileName);
        }

        InvalidateOrphanDiskScanCache();

        return Ok(new
        {
            ok = true,
            dryRun = request.DryRun,
            deleted,
            skipped,
        });
    }

    [HttpPost("{sourceImageGuid:guid}/assign-to-materials")]
    [RequirePermission("materials.update")]
    public async Task<ActionResult<MaterialImageAssignResponse>> AssignToMaterials(
        Guid sourceImageGuid,
        [FromBody] MaterialImageAssignRequest request,
        CancellationToken cancellationToken)
    {
        if (sourceImageGuid == Guid.Empty)
        {
            return BadRequest(new { message = "Source image GUID is required." });
        }

        var materialGuids = (request.MaterialGuids ?? [])
            .Where(guid => guid != Guid.Empty)
            .Distinct()
            .Take(50)
            .ToArray();
        if (materialGuids.Length == 0)
        {
            return BadRequest(new { message = "At least one material GUID is required." });
        }

        var sourceImage = await mainDbContext.MaterialImages
            .AsNoTracking()
            .SingleOrDefaultAsync(image => image.Guid == sourceImageGuid, cancellationToken);
        if (sourceImage is null)
        {
            return NotFound(new { message = "Source image was not found." });
        }

        var settings = await imageSettingsService.GetAsync(cancellationToken);
        var sourcePath = ResolveExistingImagePath(sourceImage.Name, settings.ImagesDirectory);
        if (string.IsNullOrWhiteSpace(sourcePath) || !System.IO.File.Exists(sourcePath))
        {
            return BadRequest(new { message = "Source image file was not found on disk." });
        }

        var materials = await mainDbContext.Materials
            .Where(material => materialGuids.Contains(material.Guid))
            .ToListAsync(cancellationToken);
        if (materials.Count == 0)
        {
            return BadRequest(new { message = "No valid materials were found for assignment." });
        }

        var extension = Path.GetExtension(sourcePath);
        var orderedMaterials = materials.OrderBy(material => material.Name).ToList();
        var previousPictureGuids = orderedMaterials.ToDictionary(
            material => material.Guid,
            material => material.PictureGuid);
        var createdImages = new List<MaterialImageRecord>(orderedMaterials.Count);
        var savedFiles = new List<string>(orderedMaterials.Count);
        var responses = new List<MaterialImageAssignItemResponse>(orderedMaterials.Count);

        try
        {
            foreach (var material in orderedMaterials)
            {
                cancellationToken.ThrowIfCancellationRequested();

                var preferredFileName = BuildMaterialImageFileName(material, extension);
                var storedFile = await imageStorageService.CopyFromPathAsync(
                    sourcePath,
                    preferredFileName,
                    replaceExisting: true,
                    cancellationToken);

                savedFiles.Add(storedFile.ImagePath);
                var image = new MaterialImageRecord
                {
                    Guid = Guid.NewGuid(),
                    Name = storedFile.ImagePath,
                };
                createdImages.Add(image);
            }

            mainDbContext.MaterialImages.AddRange(createdImages);
            await mainDbContext.SaveChangesAsync(cancellationToken);
        }
        catch
        {
            await DeleteUnreferencedSavedFilesAsync(savedFiles, cancellationToken);
            throw;
        }

        for (var index = 0; index < orderedMaterials.Count; index++)
        {
            var material = orderedMaterials[index];
            var image = createdImages[index];
            var linked = await LinkImageToMaterialInternalAsync(image.Guid, material.Guid, cancellationToken);
            if (linked != MaterialImageLinkOutcome.Linked)
            {
                return linked switch
                {
                    MaterialImageLinkOutcome.ImageMissing => NotFound(new { message = "Image was not found.", materialGuid = material.Guid }),
                    MaterialImageLinkOutcome.FileMissing => Conflict(new
                    {
                        message = "Image file is missing on disk, so the material was not linked.",
                        materialGuid = material.Guid,
                    }),
                    _ => NotFound(new { message = "Material was not found.", materialGuid = material.Guid }),
                };
            }

            responses.Add(new MaterialImageAssignItemResponse(
                material.Guid,
                material.Name ?? string.Empty,
                material.Code,
                image.Guid,
                Path.GetFileName(image.Name ?? string.Empty)));
        }

        var stagingDeleted = false;
        var stagingStillLinked = false;
        if (responses.Count == orderedMaterials.Count)
        {
            for (var index = 0; index < orderedMaterials.Count; index++)
            {
                var material = orderedMaterials[index];
                var image = createdImages[index];
                var preferredFileName = BuildMaterialImageFileName(material, extension);
                if (previousPictureGuids.TryGetValue(material.Guid, out var previousGuid)
                    && previousGuid is Guid oldGuid
                    && oldGuid != image.Guid)
                {
                    await DeleteImageRecordIfUnlinkedAsync(oldGuid, cancellationToken);
                }

                await RetireSupersededMaterialImagesAsync(
                    preferredFileName,
                    image.Guid,
                    sourceImageGuid,
                    cancellationToken);
            }

            (stagingDeleted, stagingStillLinked) =
                await TryDeleteStagingSourceAfterAssignAsync(sourceImageGuid, cancellationToken);
        }

        return Ok(new MaterialImageAssignResponse(
            sourceImageGuid,
            responses,
            stagingDeleted,
            stagingStillLinked));
    }

    [HttpGet("{id:guid}")]
    [RequirePermission("materials.read")]
    public async Task<ActionResult<MaterialImageResponse>> GetImage(Guid id, CancellationToken cancellationToken)
    {
        var image = await mainDbContext.MaterialImages
            .AsNoTracking()
            .SingleOrDefaultAsync(item => item.Guid == id, cancellationToken);
        if (image is null)
        {
            return NotFound();
        }

        var linkedMaterialGuid = await mainDbContext.Materials
            .AsNoTracking()
            .Where(material => material.PictureGuid == id)
            .OrderBy(material => material.Guid)
            .Select(material => (Guid?)material.Guid)
            .FirstOrDefaultAsync(cancellationToken);

        var settings = await imageSettingsService.GetAsync(cancellationToken);
        return Ok(ToResponse(image, linkedMaterialGuid, settings));
    }

    [HttpGet("{id:guid}/file")]
    [RequirePermission("materials.read")]
    public async Task<IActionResult> GetImageFile(Guid id, CancellationToken cancellationToken)
    {
        var image = await mainDbContext.MaterialImages
            .AsNoTracking()
            .SingleOrDefaultAsync(item => item.Guid == id, cancellationToken);

        if (image is null)
        {
            return NotFound();
        }

        var settings = await imageSettingsService.GetAsync(cancellationToken);
        var imagePath = ResolveExistingImagePath(Path.GetFileName(image.Name), settings.ImagesDirectory);
        if (string.IsNullOrWhiteSpace(imagePath))
        {
            return NotFound();
        }

        return PhysicalFile(imagePath, GetContentType(imagePath), Path.GetFileName(imagePath));
    }

    [HttpGet("{id:guid}/thumbnail")]
    [RequirePermission("materials.read")]
    public Task<IActionResult> GetThumbnail(Guid id, CancellationToken cancellationToken) =>
        GetImageFile(id, cancellationToken);

    [HttpPost]
    [RequirePermission("materials.update")]
    [Consumes("multipart/form-data")]
    public async Task<ActionResult> UploadImage([FromForm] UploadMaterialImageRequest request, CancellationToken cancellationToken)
    {
        var files = (request.Files ?? [])
            .Where(file => file.Length > 0)
            .ToList();

        if (files.Count == 0)
        {
            return BadRequest(new { message = "At least one image file is required." });
        }

        // MaterialGuid is ignored when uploading multiple files.
        var effectiveMaterialGuid = files.Count == 1 ? request.MaterialGuid : null;

        if (effectiveMaterialGuid is Guid materialGuid && materialGuid == Guid.Empty)
        {
            return BadRequest(new { message = "MaterialGuid cannot be empty." });
        }

        var createdImages = new List<MaterialImageRecord>(files.Count);
        var savedFiles = new List<string>(files.Count);
        MaterialRecord? materialToLink = null;
        Guid? replacedPictureGuid = null;
        string? linkedPreferredFileName = null;
        if (effectiveMaterialGuid is Guid linkedMaterialGuid)
        {
            materialToLink = await mainDbContext.Materials
                .SingleOrDefaultAsync(material => material.Guid == linkedMaterialGuid, cancellationToken);
            if (materialToLink is null)
            {
                return BadRequest(new { message = "Material GUID is invalid.", materialGuid = linkedMaterialGuid });
            }

            replacedPictureGuid = materialToLink.PictureGuid;
        }

        foreach (var file in files)
        {
            StoredImageFile storedFile;
            try
            {
                if (materialToLink is not null)
                {
                    linkedPreferredFileName = BuildMaterialImageFileName(
                        materialToLink,
                        Path.GetExtension(Path.GetFileName(file.FileName)));
                }

                storedFile = await imageStorageService.SaveAsync(
                    file,
                    replaceExisting: materialToLink is not null,
                    cancellationToken,
                    linkedPreferredFileName);
            }
            catch (InvalidOperationException exception)
            {
                await DeleteUnreferencedSavedFilesAsync(savedFiles, cancellationToken);

                return BadRequest(new { message = exception.Message, fileName = file.FileName });
            }

            savedFiles.Add(storedFile.ImagePath);
            var image = new MaterialImageRecord
            {
                Guid = Guid.NewGuid(),
                Name = storedFile.ImagePath
            };

            createdImages.Add(image);
        }

        try
        {
            mainDbContext.MaterialImages.AddRange(createdImages);
            await mainDbContext.SaveChangesAsync(cancellationToken);
        }
        catch
        {
            await DeleteUnreferencedSavedFilesAsync(savedFiles, cancellationToken);
            throw;
        }

        if (effectiveMaterialGuid is Guid materialGuidToLink && materialToLink is not null)
        {
            var linked = await LinkImageToMaterialInternalAsync(createdImages[0].Guid, materialGuidToLink, cancellationToken);
            if (linked != MaterialImageLinkOutcome.Linked)
            {
                return ImageLinkFailure(linked, materialGuidToLink);
            }

            if (replacedPictureGuid is Guid oldGuid && oldGuid != createdImages[0].Guid)
            {
                await DeleteImageRecordIfUnlinkedAsync(oldGuid, cancellationToken);
            }

            if (!string.IsNullOrWhiteSpace(linkedPreferredFileName))
            {
                await RetireSupersededMaterialImagesAsync(
                    linkedPreferredFileName,
                    createdImages[0].Guid,
                    null,
                    cancellationToken);
            }
        }

        var settings = await imageSettingsService.GetAsync(cancellationToken);
        if (createdImages.Count == 1)
        {
            Guid? linkedMaterial = effectiveMaterialGuid;
            var response = ToResponse(createdImages[0], linkedMaterial, settings);
            return CreatedAtAction(nameof(GetImage), new { id = createdImages[0].Guid }, response);
        }

        var responseItems = createdImages
            .Select(image => ToResponse(image, null, settings))
            .ToArray();
        return Ok(responseItems);
    }

    [HttpPut("links/materials/{materialGuid:guid}/images/{imageGuid:guid}")]
    [RequirePermission("materials.update")]
    public async Task<IActionResult> LinkImageToMaterial(
        Guid materialGuid,
        Guid imageGuid,
        CancellationToken cancellationToken)
    {
        if (materialGuid == Guid.Empty)
        {
            return BadRequest(new { message = "MaterialGuid cannot be empty." });
        }

        if (imageGuid == Guid.Empty)
        {
            return BadRequest(new { message = "ImageGuid cannot be empty." });
        }

        var linked = await LinkImageToMaterialInternalAsync(imageGuid, materialGuid, cancellationToken);
        return linked == MaterialImageLinkOutcome.Linked
            ? NoContent()
            : ImageLinkFailure(linked, materialGuid);
    }

    [HttpPost("unlink")]
    [RequirePermission("materials.update")]
    public async Task<IActionResult> UnlinkImageFromMaterial(
        [FromBody] MaterialImageUnlinkRequest request,
        CancellationToken cancellationToken)
    {
        if (request.MaterialGuid is Guid materialGuidValue && materialGuidValue == Guid.Empty)
        {
            return BadRequest(new { message = "MaterialGuid cannot be empty." });
        }

        if (request.ImageGuid is Guid imageGuidValue && imageGuidValue == Guid.Empty)
        {
            return BadRequest(new { message = "ImageGuid cannot be empty." });
        }

        var materialGuid = request.MaterialGuid;
        var imageGuid = request.ImageGuid;

        if (!materialGuid.HasValue && !imageGuid.HasValue)
        {
            return BadRequest(new { message = "Either MaterialGuid or ImageGuid must be provided." });
        }

        var linkedMaterialsQuery = mainDbContext.Materials.AsQueryable();
        if (materialGuid.HasValue)
        {
            linkedMaterialsQuery = linkedMaterialsQuery.Where(material => material.Guid == materialGuid.Value);
        }

        if (imageGuid.HasValue)
        {
            linkedMaterialsQuery = linkedMaterialsQuery.Where(material => material.PictureGuid == imageGuid.Value);
        }

        var linkedMaterials = await linkedMaterialsQuery
            .Where(material => material.PictureGuid != null && material.PictureGuid != MaterialPictureGuid.Cleared)
            .ToListAsync(cancellationToken);

        if (linkedMaterials.Count == 0)
        {
            return NoContent();
        }

        foreach (var material in linkedMaterials)
        {
            material.PictureGuid = MaterialPictureGuid.Cleared;
        }

        await mainDbContext.SaveChangesAsync(cancellationToken);
        return NoContent();
    }

    [HttpDelete("by-file")]
    [RequirePermission("materials.update")]
    public async Task<IActionResult> DeleteImageByFileName(
        [FromQuery] string fileName,
        CancellationToken cancellationToken)
    {
        fileName = Path.GetFileName(fileName.Trim());
        if (fileName is "")
        {
            return BadRequest(new { message = "fileName is required." });
        }

        var dbByFile = await LoadDbImagesByFileNamesAsync([fileName], cancellationToken);
        if (!dbByFile.TryGetValue(fileName, out var stub))
        {
            return NotFound(new { message = "Image file was not found in bm000.", fileName });
        }

        var image = await mainDbContext.MaterialImages
            .SingleOrDefaultAsync(item => item.Guid == stub.Guid, cancellationToken);
        if (image is null)
        {
            return NotFound(new { message = "Image file was not found in bm000.", fileName });
        }

        return await DeleteImageRecordAsync(image, cancellationToken);
    }

    /// <summary>
    /// POST fallback for hosts/proxies that block HTTP DELETE (IIS WebDAV → 405).
    /// </summary>
    [HttpPost("by-file/delete")]
    [RequirePermission("materials.update")]
    public Task<IActionResult> DeleteImageByFileNamePost(
        [FromQuery] string fileName,
        CancellationToken cancellationToken) =>
        DeleteImageByFileName(fileName, cancellationToken);

    [HttpDelete("{id:guid}")]
    [RequirePermission("materials.update")]
    public async Task<IActionResult> DeleteImage(Guid id, CancellationToken cancellationToken)
    {
        var image = await mainDbContext.MaterialImages
            .SingleOrDefaultAsync(item => item.Guid == id, cancellationToken);
        if (image is null)
        {
            return NotFound();
        }

        return await DeleteImageRecordAsync(image, cancellationToken);
    }

    /// <summary>
    /// POST fallback for hosts/proxies that block HTTP DELETE (IIS WebDAV → 405).
    /// </summary>
    [HttpPost("{id:guid}/delete")]
    [RequirePermission("materials.update")]
    public Task<IActionResult> DeleteImagePost(Guid id, CancellationToken cancellationToken) =>
        DeleteImage(id, cancellationToken);

    private async Task<IActionResult> DeleteImageRecordAsync(
        MaterialImageRecord image,
        CancellationToken cancellationToken)
    {
        var deleted = await DeleteImageRecordInternalAsync(image, cancellationToken);
        if (!deleted)
        {
            return StatusCode(500, new { message = "Failed to delete image record from bm000." });
        }

        return NoContent();
    }

    private async Task<bool> DeleteImageRecordInternalAsync(
        MaterialImageRecord image,
        CancellationToken cancellationToken)
    {
        var id = image.Guid;
        var imageName = image.Name;

        var linkedMaterials = await mainDbContext.Materials
            .Where(material => material.PictureGuid == id)
            .ToListAsync(cancellationToken);
        foreach (var material in linkedMaterials)
        {
            material.PictureGuid = MaterialPictureGuid.Cleared;
        }

        mainDbContext.MaterialImages.Remove(image);
        await mainDbContext.SaveChangesAsync(cancellationToken);

        var stillExists = await mainDbContext.MaterialImages
            .AsNoTracking()
            .AnyAsync(item => item.Guid == id, cancellationToken);
        if (stillExists)
        {
            await mainDbContext.Database.ExecuteSqlRawAsync(
                "DELETE FROM bm000 WHERE [GUID] = {0}",
                id);
        }

        stillExists = await mainDbContext.MaterialImages
            .AsNoTracking()
            .AnyAsync(item => item.Guid == id, cancellationToken);
        if (stillExists)
        {
            return false;
        }

        var settings = await imageSettingsService.GetAsync(cancellationToken);
        var storedFileName = ExtractFileName(imageName);
        if (!await ImageFileIsReferencedAsync(storedFileName, null, cancellationToken))
        {
            var imagePath = ResolveImagePath(imageName, settings.ImagesDirectory);
            imageStorageService.DeleteFile(imagePath);
        }

        return true;
    }

    private async Task DeleteUnreferencedSavedFilesAsync(
        IReadOnlyCollection<string> savedFiles,
        CancellationToken cancellationToken)
    {
        foreach (var savedFile in savedFiles)
        {
            if (await ImageFileIsReferencedAsync(Path.GetFileName(savedFile), null, cancellationToken))
            {
                continue;
            }

            imageStorageService.DeleteFile(savedFile);
        }
    }

    private async Task DeleteImageRecordIfUnlinkedAsync(Guid imageGuid, CancellationToken cancellationToken)
    {
        if (!MaterialPictureGuid.HasImage(imageGuid))
        {
            return;
        }

        var stillLinked = await mainDbContext.Materials
            .AsNoTracking()
            .AnyAsync(item => item.PictureGuid == imageGuid, cancellationToken);
        if (stillLinked)
        {
            return;
        }

        var image = await mainDbContext.MaterialImages
            .SingleOrDefaultAsync(item => item.Guid == imageGuid, cancellationToken);
        if (image is null)
        {
            return;
        }

        await DeleteImageRecordInternalAsync(image, cancellationToken);
    }

    /// <summary>
    /// Removes leftover rows that used this material-code filename.
    /// Runs only after the new image row exists and is linked, and never deletes a file another row still names.
    /// </summary>
    private async Task RetireSupersededMaterialImagesAsync(
        string preferredFileName,
        Guid linkedImageGuid,
        Guid? preserveImageGuid,
        CancellationToken cancellationToken)
    {
        var preferredBase = Path.GetFileName(preferredFileName);
        var codeBase = Path.GetFileNameWithoutExtension(preferredBase);
        var extension = Path.GetExtension(preferredBase);
        if (string.IsNullOrWhiteSpace(codeBase))
        {
            return;
        }

        var staleImages = await mainDbContext.MaterialImages
            .Where(image => image.Name != null && image.Name.Contains(codeBase))
            .ToListAsync(cancellationToken);
        foreach (var staleImage in staleImages)
        {
            if (staleImage.Guid == linkedImageGuid || staleImage.Guid == preserveImageGuid)
            {
                continue;
            }

            var fileName = ExtractFileName(staleImage.Name);
            if (fileName is null || !IsSameMaterialCodeFamily(fileName, codeBase, extension))
            {
                continue;
            }

            var stillLinked = await mainDbContext.Materials
                .AsNoTracking()
                .AnyAsync(item => item.PictureGuid == staleImage.Guid, cancellationToken);
            if (stillLinked)
            {
                continue;
            }

            await DeleteImageRecordInternalAsync(staleImage, cancellationToken);
        }
    }

    private async Task<bool> ImageFileIsReferencedAsync(
        string? fileName,
        Guid? exceptImageGuid,
        CancellationToken cancellationToken)
    {
        var target = ExtractFileName(fileName);
        if (string.IsNullOrWhiteSpace(target))
        {
            return false;
        }

        var rows = await mainDbContext.MaterialImages
            .AsNoTracking()
            .Where(image => image.Name != null && image.Name.Contains(target))
            .Select(image => new { image.Guid, image.Name })
            .ToListAsync(cancellationToken);

        return rows.Any(row =>
            row.Guid != exceptImageGuid
            && string.Equals(ExtractFileName(row.Name), target, StringComparison.OrdinalIgnoreCase));
    }

    private static bool IsSameMaterialCodeFamily(string fileName, string codeBase, string extension)
    {
        var name = Path.GetFileNameWithoutExtension(fileName);
        var fileExtension = Path.GetExtension(fileName);
        if (!fileExtension.Equals(extension, StringComparison.OrdinalIgnoreCase))
        {
            return false;
        }

        if (string.Equals(name, codeBase, StringComparison.OrdinalIgnoreCase))
        {
            return true;
        }

        if (!name.StartsWith(codeBase + "_", StringComparison.OrdinalIgnoreCase))
        {
            return false;
        }

        var suffix = name[(codeBase.Length + 1)..];
        return suffix.Length > 0 && suffix.All(char.IsDigit);
    }

    /// <returns>(deleted, stillLinked) — deleted means the staging bm000 row is gone.</returns>
    private async Task<(bool Deleted, bool StillLinked)> TryDeleteStagingSourceAfterAssignAsync(
        Guid sourceImageGuid,
        CancellationToken cancellationToken)
    {
        var stillLinked = await mainDbContext.Materials
            .AsNoTracking()
            .AnyAsync(material => material.PictureGuid == sourceImageGuid, cancellationToken);
        if (stillLinked)
        {
            return (false, true);
        }

        var staging = await mainDbContext.MaterialImages
            .SingleOrDefaultAsync(image => image.Guid == sourceImageGuid, cancellationToken);
        if (staging is null)
        {
            return (true, false);
        }

        var imageName = staging.Name;
        var stagingGuid = staging.Guid;
        mainDbContext.MaterialImages.Remove(staging);
        await mainDbContext.SaveChangesAsync(cancellationToken);

        var stillExists = await mainDbContext.MaterialImages
            .AsNoTracking()
            .AnyAsync(item => item.Guid == sourceImageGuid, cancellationToken);
        if (stillExists)
        {
            await mainDbContext.Database.ExecuteSqlRawAsync(
                "DELETE FROM bm000 WHERE [GUID] = {0}",
                sourceImageGuid);
        }

        stillExists = await mainDbContext.MaterialImages
            .AsNoTracking()
            .AnyAsync(item => item.Guid == sourceImageGuid, cancellationToken);
        if (stillExists)
        {
            return (false, false);
        }

        var settings = await imageSettingsService.GetAsync(cancellationToken);
        var storedFileName = ExtractFileName(imageName);
        if (!await ImageFileIsReferencedAsync(storedFileName, stagingGuid, cancellationToken))
        {
            var imagePath = ResolveExistingImagePath(imageName, settings.ImagesDirectory)
                ?? ResolveImagePath(imageName, settings.ImagesDirectory);
            imageStorageService.DeleteFile(imagePath);
        }

        return (true, false);
    }

    [HttpGet("/api/materials/{materialGuid:guid}/images")]
    [RequirePermission("materials.read")]
    public async Task<ActionResult<IReadOnlyCollection<MaterialImageResponse>>> GetMaterialImages(Guid materialGuid, CancellationToken cancellationToken)
    {
        var material = await mainDbContext.Materials
            .AsNoTracking()
            .Where(item => item.Guid == materialGuid)
            .Select(item => new { item.Guid, item.PictureGuid })
            .SingleOrDefaultAsync(cancellationToken);

        if (material is null)
        {
            return NotFound();
        }

        if (!MaterialPictureGuid.HasImage(material.PictureGuid))
        {
            return Ok(Array.Empty<MaterialImageResponse>());
        }

        var image = await mainDbContext.MaterialImages
            .AsNoTracking()
            .SingleOrDefaultAsync(item => item.Guid == material.PictureGuid!.Value, cancellationToken);

        if (image is null)
        {
            return Ok(Array.Empty<MaterialImageResponse>());
        }

        var settings = await imageSettingsService.GetAsync(cancellationToken);
        return Ok(new[]
        {
            ToResponse(image, material.Guid, settings)
        });
    }

    [HttpGet("download")]
    [RequirePermission("materials.read")]
    public async Task<IActionResult> DownloadImages(
        [FromQuery] bool? linked = null,
        [FromQuery] Guid? materialGuid = null,
        CancellationToken cancellationToken = default)
    {
        var images = await BuildImageQuery(linked, materialGuid)
            .OrderBy(image => image.Name)
            .ToListAsync(cancellationToken);

        return await DownloadImagesAsZipAsync(images, "material-images", cancellationToken);
    }

    [HttpGet("download/materials")]
    [RequirePermission("materials.read")]
    public async Task<IActionResult> DownloadMaterialImagesByFilter(
        [FromQuery] string? search = null,
        [FromQuery] Guid? storeGuid = null,
        [FromQuery] string? storeGuids = null,
        [FromQuery] string? countryOfOrigin = null,
        [FromQuery] string? countryOfOrigins = null,
        [FromQuery] string? manufacturer = null,
        [FromQuery] string? manufacturers = null,
        [FromQuery] string? sizeRange = null,
        [FromQuery] string? sizeRanges = null,
        [FromQuery] string? materialType = null,
        [FromQuery] string? materialTypes = null,
        [FromQuery] string? ageCategory = null,
        [FromQuery] string? ageCategories = null,
        [FromQuery] Guid? groupGuid = null,
        [FromQuery] string? groupGuids = null,
        [FromQuery] double? minWarehouseQuantity = null,
        [FromQuery] double? maxWarehouseQuantity = null,
        [FromQuery] bool? isAvailable = null,
        CancellationToken cancellationToken = default)
    {
        var selectedStoreGuids = ParseGuids(storeGuid, storeGuids);
        var selectedGroupGuids = ParseGuids(groupGuid, groupGuids);
        var materialQuery = mainDbContext.Materials
            .AsNoTracking()
            .Where(material => material.PictureGuid != null && material.PictureGuid != MaterialPictureGuid.Cleared);

        materialQuery = ApplyStoreAndQuantityFilters(
            materialQuery,
            selectedStoreGuids,
            minWarehouseQuantity,
            maxWarehouseQuantity,
            isAvailable);

        materialQuery = ApplyTextFilters(
            materialQuery,
            countryOfOrigin,
            countryOfOrigins,
            manufacturer,
            manufacturers,
            sizeRange,
            sizeRanges,
            materialType,
            materialTypes,
            ageCategory,
            ageCategories);

        if (selectedGroupGuids.Count > 0)
        {
            materialQuery = materialQuery.Where(material =>
                material.GroupGuid.HasValue && selectedGroupGuids.Contains(material.GroupGuid.Value));
        }

        if (!string.IsNullOrWhiteSpace(search))
        {
            var term = search.Trim();
            var exactCodeExists = await mainDbContext.Materials
                .AsNoTracking()
                .AnyAsync(material => material.Code == term, cancellationToken);

            materialQuery = exactCodeExists
                ? materialQuery.Where(material => material.Code == term)
                : materialQuery.Where(material =>
                    (material.Name != null && material.Name.Contains(term)) ||
                    (material.LatinName != null && material.LatinName.Contains(term)) ||
                    (material.Code != null && material.Code.Contains(term)) ||
                    (material.BarCode != null && material.BarCode.Contains(term)) ||
                    (material.BarCode2 != null && material.BarCode2.Contains(term)) ||
                    (material.BarCode3 != null && material.BarCode3.Contains(term)));
        }

        var imageGuids = await materialQuery
            .Select(material => material.PictureGuid!.Value)
            .Distinct()
            .ToListAsync(cancellationToken);

        var images = imageGuids.Count == 0
            ? []
            : await mainDbContext.MaterialImages
                .AsNoTracking()
                .Where(image => imageGuids.Contains(image.Guid))
                .OrderBy(image => image.Name)
                .ToListAsync(cancellationToken);

        return await DownloadImagesAsZipAsync(images, "filtered-material-images", cancellationToken);
    }

    [HttpGet("download/bills/{billGuid:guid}")]
    [RequirePermission("materials.read")]
    public async Task<IActionResult> DownloadBillMaterialImages(Guid billGuid, CancellationToken cancellationToken)
    {
        var materialGuids = await mainDbContext.BillItems
            .AsNoTracking()
            .Where(item => item.ParentGuid == billGuid && item.MaterialGuid.HasValue)
            .Select(item => item.MaterialGuid!.Value)
            .Distinct()
            .ToListAsync(cancellationToken);

        if (materialGuids.Count == 0)
        {
            return NotFound(new { message = "No material rows were found for this bill.", billGuid });
        }

        var imageGuids = await mainDbContext.Materials
            .AsNoTracking()
            .Where(material => materialGuids.Contains(material.Guid) && material.PictureGuid != null && material.PictureGuid != MaterialPictureGuid.Cleared)
            .Select(material => material.PictureGuid!.Value)
            .Distinct()
            .ToListAsync(cancellationToken);

        if (imageGuids.Count == 0)
        {
            return NotFound(new { message = "No image files found for this bill.", billGuid });
        }

        var images = await mainDbContext.MaterialImages
                .AsNoTracking()
                .Where(image => imageGuids.Contains(image.Guid))
                .OrderBy(image => image.Name)
                .ToListAsync(cancellationToken);

        return await DownloadImagesAsZipAsync(images, $"bill-{billGuid:N}-images", cancellationToken);
    }

    private IQueryable<MaterialImageRecord> BuildImageQuery(bool? linked, Guid? materialGuid)
    {
        var query = mainDbContext.MaterialImages.AsNoTracking();
        var linkedImageGuids = mainDbContext.Materials
            .AsNoTracking()
            .Where(material => material.PictureGuid != null && material.PictureGuid != MaterialPictureGuid.Cleared)
            .Select(material => material.PictureGuid!.Value);

        if (materialGuid is not null)
        {
            query = query.Where(image =>
                mainDbContext.Materials.Any(material =>
                    material.Guid == materialGuid.Value &&
                    material.PictureGuid == image.Guid));
        }

        if (linked is true)
        {
            query = query.Where(image => linkedImageGuids.Contains(image.Guid));
        }
        else if (linked is false)
        {
            query = query.Where(image => !linkedImageGuids.Contains(image.Guid));
        }

        return query;
    }

    private async Task<Dictionary<Guid, Guid?>> GetLinkedMaterialByImageAsync(
        IReadOnlyCollection<MaterialImageRecord> images,
        CancellationToken cancellationToken)
    {
        if (images.Count == 0)
        {
            return [];
        }

        var imageGuids = images.Select(image => image.Guid).ToArray();
        var links = await mainDbContext.Materials
            .AsNoTracking()
            .Where(material => material.PictureGuid != null && material.PictureGuid != MaterialPictureGuid.Cleared && imageGuids.Contains(material.PictureGuid.Value))
            .Select(material => new { ImageGuid = material.PictureGuid!.Value, MaterialGuid = (Guid?)material.Guid })
            .ToListAsync(cancellationToken);

        return links
            .GroupBy(link => link.ImageGuid)
            .ToDictionary(
                group => group.Key,
                group => group
                    .OrderBy(item => item.MaterialGuid)
                    .Select(item => item.MaterialGuid)
                    .FirstOrDefault());
    }

    private enum MaterialImageLinkOutcome
    {
        Linked,
        MaterialMissing,
        ImageMissing,
        FileMissing,
    }

    private ActionResult ImageLinkFailure(MaterialImageLinkOutcome outcome, Guid materialGuid)
    {
        return outcome switch
        {
            MaterialImageLinkOutcome.ImageMissing => NotFound(new { message = "Image was not found.", materialGuid }),
            MaterialImageLinkOutcome.FileMissing => Conflict(new
            {
                message = "Image file is missing on disk, so the material was not linked.",
                materialGuid,
            }),
            _ => NotFound(new { message = "Material was not found.", materialGuid }),
        };
    }

    private async Task<MaterialImageLinkOutcome> LinkImageToMaterialInternalAsync(Guid imageGuid, Guid materialGuid, CancellationToken cancellationToken)
    {
        var material = await mainDbContext.Materials
            .SingleOrDefaultAsync(item => item.Guid == materialGuid, cancellationToken);
        if (material is null)
        {
            return MaterialImageLinkOutcome.MaterialMissing;
        }

        var image = await mainDbContext.MaterialImages
            .AsNoTracking()
            .SingleOrDefaultAsync(item => item.Guid == imageGuid, cancellationToken);
        if (image is null)
        {
            return MaterialImageLinkOutcome.ImageMissing;
        }

        var settings = await imageSettingsService.GetAsync(cancellationToken);
        var imagePath = ResolveExistingImagePath(Path.GetFileName(image.Name), settings.ImagesDirectory);
        if (string.IsNullOrWhiteSpace(imagePath) || !System.IO.File.Exists(imagePath) || new FileInfo(imagePath).Length <= 0)
        {
            return MaterialImageLinkOutcome.FileMissing;
        }

        var linkedMaterials = await mainDbContext.Materials
            .Where(item => item.PictureGuid == imageGuid && item.Guid != materialGuid)
            .ToListAsync(cancellationToken);
        foreach (var linkedMaterial in linkedMaterials)
        {
            linkedMaterial.PictureGuid = MaterialPictureGuid.Cleared;
        }

        material.PictureGuid = imageGuid;
        await mainDbContext.SaveChangesAsync(cancellationToken);
        return MaterialImageLinkOutcome.Linked;
    }

    private async Task<IActionResult> DownloadImagesAsZipAsync(
        IReadOnlyCollection<MaterialImageRecord> images,
        string archiveName,
        CancellationToken cancellationToken)
    {
        var settings = await imageSettingsService.GetAsync(cancellationToken);
        var files = images
            .Select(image => ResolveExistingImagePath(image.Name, settings.ImagesDirectory))
            .Where(path => !string.IsNullOrWhiteSpace(path))
            .Select(path => path!)
            .Distinct(StringComparer.OrdinalIgnoreCase)
            .ToArray();

        if (files.Length == 0)
        {
            return NotFound(new { message = "No image files found for this request." });
        }

        Response.ContentType = "application/zip";
        Response.Headers.ContentDisposition = $"attachment; filename=\"{SanitizeFileName(archiveName)}.zip\"";

        var tempPath = Path.Combine(Path.GetTempPath(), $"matzip-{Guid.NewGuid():N}.zip");
        try
        {
            await using (var zipFileStream = new FileStream(
                tempPath,
                FileMode.CreateNew,
                FileAccess.ReadWrite,
                FileShare.None,
                bufferSize: 81920,
                options: FileOptions.Asynchronous))
            {
                using (var archive = new ZipArchive(zipFileStream, ZipArchiveMode.Create, leaveOpen: true))
                {
                    var usedEntryNames = new HashSet<string>(StringComparer.OrdinalIgnoreCase);
                    foreach (var path in files)
                    {
                        cancellationToken.ThrowIfCancellationRequested();

                        var entryName = CreateUniqueEntryName(Path.GetFileName(path), usedEntryNames);
                        var entry = archive.CreateEntry(entryName, CompressionLevel.Fastest);
                        await using var archiveStream = entry.Open();
                        await using var fileStream = new FileStream(
                            path,
                            FileMode.Open,
                            FileAccess.Read,
                            FileShare.Read,
                            bufferSize: 81920,
                            options: FileOptions.Asynchronous | FileOptions.SequentialScan);
                        await fileStream.CopyToAsync(archiveStream, cancellationToken);
                    }
                }

                zipFileStream.Position = 0;
                await zipFileStream.CopyToAsync(Response.Body, cancellationToken);
            }
        }
        finally
        {
            if (System.IO.File.Exists(tempPath))
            {
                System.IO.File.Delete(tempPath);
            }
        }

        return new EmptyResult();
    }

    private static string CreateUniqueEntryName(string fileName, ISet<string> usedEntryNames)
    {
        var baseName = Path.GetFileNameWithoutExtension(fileName);
        var extension = Path.GetExtension(fileName);
        var candidate = fileName;
        var counter = 1;

        while (!usedEntryNames.Add(candidate))
        {
            candidate = $"{baseName}_{counter}{extension}";
            counter++;
        }

        return candidate;
    }

    private static string SanitizeFileName(string fileName)
    {
        var invalid = Path.GetInvalidFileNameChars();
        var sanitized = new string(fileName.Select(ch => invalid.Contains(ch) ? '_' : ch).ToArray()).Trim();
        return string.IsNullOrWhiteSpace(sanitized) ? "material-images" : sanitized;
    }

    private static MaterialImageResponse ToResponse(
        MaterialImageRecord image,
        Guid? materialGuid,
        ImageStorageSettings settings)
    {
        var imagePath = ResolveExistingImagePath(image.Name, settings.ImagesDirectory)
            ?? ResolveImagePath(image.Name, settings.ImagesDirectory);
        var imageExists = System.IO.File.Exists(imagePath);
        var storedFileName = ExtractFileName(image.Name) ?? Path.GetFileName(imagePath);
        var createdAt = imageExists
            ? new DateTimeOffset(System.IO.File.GetCreationTimeUtc(imagePath), TimeSpan.Zero)
            : DateTimeOffset.UnixEpoch;
        DateTimeOffset? updatedAt = imageExists
            ? new DateTimeOffset(System.IO.File.GetLastWriteTimeUtc(imagePath), TimeSpan.Zero)
            : null;

        return new MaterialImageResponse(
            image.Guid,
            imagePath,
            null,
            storedFileName,
            storedFileName,
            GetContentType(string.IsNullOrWhiteSpace(imagePath) ? storedFileName : imagePath),
            imageExists ? new FileInfo(imagePath).Length : 0,
            materialGuid,
            createdAt,
            updatedAt);
    }

    private IQueryable<MaterialRecord> ApplyStoreAndQuantityFilters(
        IQueryable<MaterialRecord> query,
        IReadOnlyCollection<Guid> selectedStoreGuids,
        double? minWarehouseQuantity,
        double? maxWarehouseQuantity,
        bool? isAvailable) =>
        MaterialStoreInventoryQuery.ApplyStoreAndQuantityFilters(
            mainDbContext,
            query,
            selectedStoreGuids,
            minWarehouseQuantity,
            maxWarehouseQuantity,
            isAvailable);

    private static IQueryable<MaterialRecord> ApplyTextFilters(
        IQueryable<MaterialRecord> query,
        string? countryOfOrigin,
        string? countryOfOrigins,
        string? manufacturer,
        string? manufacturers,
        string? sizeRange,
        string? sizeRanges,
        string? materialType,
        string? materialTypes,
        string? ageCategory,
        string? ageCategories)
    {
        query = ApplyContainsAny(query, material => material.Origin, countryOfOrigin, countryOfOrigins);
        query = ApplyContainsAny(query, material => material.Company, manufacturer, manufacturers);
        query = ApplyContainsAny(query, material => material.Dim, sizeRange, sizeRanges);
        query = ApplyContainsAny(query, material => material.Color, materialType, materialTypes);
        query = ApplyContainsAny(query, material => material.Provenance, ageCategory, ageCategories);
        return query;
    }

    private static IQueryable<MaterialRecord> ApplyContainsAny(
        IQueryable<MaterialRecord> query,
        Expression<Func<MaterialRecord, string?>> selector,
        params string?[] inputs)
    {
        var values = ParseTextValues(inputs);
        if (values.Count == 0)
        {
            return query;
        }

        var parameter = selector.Parameters[0];
        var property = selector.Body;
        var containsMethod = typeof(string).GetMethod(nameof(string.Contains), [typeof(string)])
            ?? throw new InvalidOperationException("string.Contains(string) method was not found.");
        var notNull = Expression.NotEqual(property, Expression.Constant(null, typeof(string)));

        Expression? body = null;
        foreach (var value in values)
        {
            var contains = Expression.Call(property, containsMethod, Expression.Constant(value));
            var clause = Expression.AndAlso(notNull, contains);
            body = body is null ? clause : Expression.OrElse(body, clause);
        }

        return query.Where(Expression.Lambda<Func<MaterialRecord, bool>>(body!, parameter));
    }

    private static IReadOnlyCollection<Guid> ParseGuids(Guid? singleGuid, string? commaSeparatedGuids)
    {
        var parsed = new HashSet<Guid>();
        if (singleGuid is not null)
        {
            parsed.Add(singleGuid.Value);
        }

        if (!string.IsNullOrWhiteSpace(commaSeparatedGuids))
        {
            foreach (var value in commaSeparatedGuids.Split(',', StringSplitOptions.TrimEntries | StringSplitOptions.RemoveEmptyEntries))
            {
                if (Guid.TryParse(value, out var parsedGuid))
                {
                    parsed.Add(parsedGuid);
                }
            }
        }

        return parsed.ToArray();
    }

    private static IReadOnlyCollection<string> ParseTextValues(params string?[] inputs)
    {
        return inputs
            .Where(input => !string.IsNullOrWhiteSpace(input))
            .SelectMany(input => input!.Split(',', StringSplitOptions.TrimEntries | StringSplitOptions.RemoveEmptyEntries))
            .Where(value => !string.IsNullOrWhiteSpace(value))
            .Distinct(StringComparer.OrdinalIgnoreCase)
            .ToArray();
    }

    private static string ResolveImagePath(string? name, string imagesDirectory)
    {
        var fileName = ExtractFileName(name);
        if (string.IsNullOrWhiteSpace(fileName))
        {
            return string.Empty;
        }

        return Path.GetFullPath(Path.Combine(imagesDirectory, fileName));
    }

    private static string? ResolveExistingImagePath(string? name, string imagesDirectory)
    {
        var candidates = BuildImagePathCandidates(name, imagesDirectory);
        return candidates.FirstOrDefault(System.IO.File.Exists);
    }

    private static IReadOnlyCollection<string> BuildImagePathCandidates(string? name, string imagesDirectory)
    {
        var fileName = ExtractFileName(name);
        var candidates = new HashSet<string>(StringComparer.OrdinalIgnoreCase);
        if (!string.IsNullOrWhiteSpace(fileName))
        {
            candidates.Add(Path.GetFullPath(Path.Combine(imagesDirectory, fileName)));
        }

        return candidates.ToArray();
    }

    private async Task<HashSet<string>> LoadRegisteredFileNamesSetAsync(CancellationToken cancellationToken)
    {
        var names = await mainDbContext.MaterialImages
            .AsNoTracking()
            .Select(image => image.Name)
            .ToListAsync(cancellationToken);

        var set = new HashSet<string>(StringComparer.OrdinalIgnoreCase);
        foreach (var name in names)
        {
            var fileName = ExtractFileName(name);
            if (!string.IsNullOrWhiteSpace(fileName))
            {
                set.Add(fileName);
            }
        }

        return set;
    }

    private Task<(List<OrphanDiskFileRow> orphans, DateTimeOffset scannedAt)> GetOrphanDiskScanCacheAsync(
        string imagesDir,
        HashSet<string> registered,
        CancellationToken cancellationToken)
    {
        var now = DateTimeOffset.UtcNow;
        if (_orphanScanImagesDir is not null
            && string.Equals(_orphanScanImagesDir, imagesDir, StringComparison.OrdinalIgnoreCase)
            && now - _orphanScanCachedAt < OrphanDiskScanTtl)
        {
            return Task.FromResult((_orphanScanRows, _orphanScanCachedAt));
        }

        cancellationToken.ThrowIfCancellationRequested();
        var orphans = new List<OrphanDiskFileRow>();
        foreach (var path in Directory.EnumerateFiles(imagesDir))
        {
            cancellationToken.ThrowIfCancellationRequested();
            var fileName = Path.GetFileName(path);
            if (!IsMaterialImageDiskFile(fileName))
            {
                continue;
            }

            if (registered.Contains(fileName))
            {
                continue;
            }

            var fileInfo = new FileInfo(path);
            orphans.Add(new OrphanDiskFileRow(fileName, fileInfo.Length));
        }

        orphans.Sort((left, right) => string.Compare(left.FileName, right.FileName, StringComparison.OrdinalIgnoreCase));

        _orphanScanImagesDir = imagesDir;
        _orphanScanCachedAt = now;
        _orphanScanRows = orphans;

        return Task.FromResult((orphans, _orphanScanCachedAt));
    }

    private static void InvalidateOrphanDiskScanCache()
    {
        _orphanScanImagesDir = null;
        _orphanScanCachedAt = DateTimeOffset.MinValue;
        _orphanScanRows = [];
    }

    private static bool IsMaterialImageDiskFile(string fileName)
    {
        var extension = Path.GetExtension(fileName);
        return extension.Equals(".jpg", StringComparison.OrdinalIgnoreCase)
            || extension.Equals(".jpeg", StringComparison.OrdinalIgnoreCase)
            || extension.Equals(".png", StringComparison.OrdinalIgnoreCase)
            || extension.Equals(".gif", StringComparison.OrdinalIgnoreCase)
            || extension.Equals(".bmp", StringComparison.OrdinalIgnoreCase)
            || extension.Equals(".webp", StringComparison.OrdinalIgnoreCase);
    }

    private sealed record OrphanDiskFileRow(string FileName, long SizeBytes);

    private static string? ExtractFileName(string? pathLikeValue)
    {
        if (string.IsNullOrWhiteSpace(pathLikeValue))
        {
            return null;
        }

        var normalized = pathLikeValue.Replace('\\', '/');
        var lastSeparator = normalized.LastIndexOf('/');
        return lastSeparator >= 0
            ? normalized[(lastSeparator + 1)..]
            : normalized;
    }

    private static string GetContentType(string path)
    {
        return Path.GetExtension(path).ToLowerInvariant() switch
        {
            ".jpg" or ".jpeg" => "image/jpeg",
            ".png" => "image/png",
            ".gif" => "image/gif",
            ".bmp" => "image/bmp",
            ".webp" => "image/webp",
            _ => "application/octet-stream"
        };
    }

    private static string BuildMaterialImageFileName(MaterialRecord material, string extension)
    {
        var code = SanitizeFileName(material.Code ?? string.Empty);
        if (string.IsNullOrWhiteSpace(code))
        {
            code = "mat_" + material.Guid.ToString("N")[..8];
        }

        if (string.IsNullOrWhiteSpace(extension) || extension is ".")
        {
            extension = ".jpg";
        }

        return $"{code}{extension}";
    }

    private async Task<Dictionary<string, MaterialImageRecord>> LoadDbImagesByFileNamesAsync(
        string[] fileNames,
        CancellationToken cancellationToken)
    {
        var result = new Dictionary<string, MaterialImageRecord>(StringComparer.OrdinalIgnoreCase);
        foreach (var fileName in fileNames.Distinct(StringComparer.OrdinalIgnoreCase))
        {
            var candidates = await mainDbContext.MaterialImages
                .AsNoTracking()
                .Where(image => image.Name != null && image.Name.Contains(fileName))
                .ToListAsync(cancellationToken);

            var image = candidates
                .FirstOrDefault(candidate =>
                    string.Equals(ExtractFileName(candidate.Name), fileName, StringComparison.OrdinalIgnoreCase));
            if (image is not null)
            {
                result[fileName] = image;
            }
        }

        return result;
    }

    private sealed record MaterialLinkDetails(
        Guid MaterialGuid,
        string MaterialName,
        string? MaterialCode);

    private async Task<Dictionary<Guid, MaterialLinkDetails>> GetLinkedMaterialDetailsByImageAsync(
        Guid[] imageGuids,
        CancellationToken cancellationToken)
    {
        if (imageGuids.Length == 0)
        {
            return [];
        }

        var rows = await mainDbContext.Materials
            .AsNoTracking()
            .Where(material => material.PictureGuid != null && material.PictureGuid != MaterialPictureGuid.Cleared && imageGuids.Contains(material.PictureGuid.Value))
            .Select(material => new
            {
                ImageGuid = material.PictureGuid!.Value,
                MaterialGuid = material.Guid,
                material.Name,
                material.Code,
            })
            .ToListAsync(cancellationToken);

        return rows
            .GroupBy(row => row.ImageGuid)
            .ToDictionary(
                group => group.Key,
                group =>
                {
                    var first = group.OrderBy(item => item.MaterialGuid).First();
                    return new MaterialLinkDetails(
                        first.MaterialGuid,
                        first.Name ?? string.Empty,
                        first.Code);
                });
    }

    private static string[] SplitSearchTokens(string? value) =>
        string.IsNullOrWhiteSpace(value)
            ? []
            : value.Split((char[]?)null, StringSplitOptions.RemoveEmptyEntries | StringSplitOptions.TrimEntries);

    private async Task<MaterialImageLookupBatchItemResponse> LookupFileOnAmineAsync(
        string fileName,
        string imagesDirectory,
        IReadOnlyDictionary<string, MaterialImageRecord> dbByFileName,
        CancellationToken cancellationToken)
    {
        if (dbByFileName.TryGetValue(fileName, out var image))
        {
            var imagePath = ResolveExistingImagePath(image.Name, imagesDirectory)
                ?? ResolveImagePath(image.Name, imagesDirectory);
            if (!System.IO.File.Exists(imagePath))
            {
                return new MaterialImageLookupBatchItemResponse(
                    fileName,
                    image.Guid,
                    0,
                    string.Empty,
                    false,
                    true);
            }

            var fileInfo = new FileInfo(imagePath);
            return new MaterialImageLookupBatchItemResponse(
                fileName,
                image.Guid,
                fileInfo.Length,
                ComputeSha256Hex(imagePath),
                true,
                true);
        }

        var directPath = Path.GetFullPath(Path.Combine(imagesDirectory, fileName));
        if (!System.IO.File.Exists(directPath))
        {
            return new MaterialImageLookupBatchItemResponse(
                fileName,
                null,
                0,
                string.Empty,
                false,
                false);
        }

        var directInfo = new FileInfo(directPath);
        var storedFileName = Path.GetFileName(directPath);
        var registered = new MaterialImageRecord
        {
            Guid = Guid.NewGuid(),
            Name = storedFileName,
        };
        mainDbContext.MaterialImages.Add(registered);
        await mainDbContext.SaveChangesAsync(cancellationToken);

        return new MaterialImageLookupBatchItemResponse(
            fileName,
            registered.Guid,
            directInfo.Length,
            ComputeSha256Hex(directPath),
            true,
            true);
    }

    private static string ComputeSha256Hex(string path)
    {
        using var stream = System.IO.File.OpenRead(path);
        var hash = System.Security.Cryptography.SHA256.HashData(stream);
        return Convert.ToHexString(hash).ToLowerInvariant();
    }
}
