CREATE TABLE IF NOT EXISTS public.emergency_incidents (
    incident_id BIGSERIAL PRIMARY KEY,
    emergency_type VARCHAR(80) NOT NULL,
    description TEXT NOT NULL,
    persons_affected INTEGER NOT NULL DEFAULT 0,
    latitude DOUBLE PRECISION NOT NULL,
    longitude DOUBLE PRECISION NOT NULL,
    gps_accuracy DOUBLE PRECISION,
    photo_path TEXT,
    status VARCHAR(40) NOT NULL DEFAULT 'reported',
    reported_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_emergency_incidents_reported_at
    ON public.emergency_incidents (reported_at DESC);