-- Per-branch price checker: warehouses and which sale price the kiosk shows.

CREATE TABLE IF NOT EXISTS price_checker_branches (
    id              UUID PRIMARY KEY,
    slug            VARCHAR(40) NOT NULL UNIQUE,
    name_ar         VARCHAR(120) NOT NULL,
    price_display   VARCHAR(10) NOT NULL DEFAULT 'both',
    store_guids     JSONB NOT NULL DEFAULT '[]'::jsonb,
    allowed_ips     TEXT NOT NULL DEFAULT '',
    sort_order      INT NOT NULL DEFAULT 0,
    enabled         BOOLEAN NOT NULL DEFAULT TRUE,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT price_checker_branches_price_display_chk
        CHECK (price_display IN ('syp', 'usd', 'both')),
    CONSTRAINT price_checker_branches_slug_chk
        CHECK (slug ~ '^[a-z0-9][a-z0-9-]{0,39}$')
);

CREATE INDEX IF NOT EXISTS price_checker_branches_sort_idx
    ON price_checker_branches (sort_order, name_ar);
