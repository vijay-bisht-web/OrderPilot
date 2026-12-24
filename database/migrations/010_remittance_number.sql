-- OrderPilot 010: remember which Delhivery remittance number each COD payment came in.
-- Optional: the app adds this column by itself the first time it needs it. Safe to run twice.
ALTER TABLE cod_remittances ADD COLUMN IF NOT EXISTS remittance_number VARCHAR(60) NULL AFTER utr;
ALTER TABLE cod_remittances ADD INDEX IF NOT EXISTS idx_remittance_number (remittance_number);
