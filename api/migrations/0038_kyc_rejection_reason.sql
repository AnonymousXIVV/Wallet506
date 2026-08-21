-- KYC rejection reasons
-- users.kyc_rejection_reason: overall rejection message shown to the client.
-- kyc_documents.rejection_reason: per-document reason set when that specific
--   document is marked Failed, so clients know exactly what to fix per file.

ALTER TABLE users ADD COLUMN kyc_rejection_reason TEXT DEFAULT NULL;
ALTER TABLE kyc_documents ADD COLUMN rejection_reason TEXT DEFAULT NULL;
