-- 007: the admin panel speaks Bengali, the shop speaks English.
-- `categories.name` stays the customer-facing English label; `name_bn` holds the
-- owner's own Bengali wording for admin screens only. Safe to run more than once.
ALTER TABLE categories ADD COLUMN IF NOT EXISTS name_bn TEXT;
