-- قیست و قەرز یەک ژمارە: a plan's instalments follow what is really owed on its
-- receipt. Only new columns — no row and no figure is removed or rewritten here.
--
-- waived_amount  the part of an instalment nobody has to pay any more (a
--                discount, or the receipt's price came down). It is kept beside
--                `amount`, so what was agreed at the start can always be read.
-- synced_at      when the plan was last lined up with its receipt; NULL = a plan
--                from before this, lined up once the first time it is shown
--                (Installment::refreshStale, its old figures go to audit_logs).
ALTER TABLE installment_schedule
    ADD COLUMN waived_amount DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER paid_amount;
ALTER TABLE installment_plans
    ADD COLUMN synced_at DATETIME NULL DEFAULT NULL;
