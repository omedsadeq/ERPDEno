/*
 * سەرچاوە مرۆییەکان — ناونیشانەکانی کار (hr/job-titles.php).
 *
 * hr_job_titles: the list a contract's «ناونیشانی کار» (clause 1) is picked
 * from, so a post is always spelled the same way and the contracts can be
 * filtered by it. One no longer used is switched off, not deleted.
 *
 * hr_contracts.job_title_id: which one was picked. The contract keeps its own
 * text beside it (hr_contracts.position, what clause 1 prints): renaming a
 * title later never changes the words of a contract already written.
 *
 * It starts with the clinic's usual posts and every post already written on an
 * employee or a contract; those contracts are tied to theirs.
 */

CREATE TABLE IF NOT EXISTS hr_job_titles (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    title      VARCHAR(150) NOT NULL,
    sort_order INT          NOT NULL DEFAULT 100,
    is_active  TINYINT(1)   NOT NULL DEFAULT 1,
    created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP    NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hr_job_title (title)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hr_contracts ADD COLUMN job_title_id INT NULL AFTER position;
ALTER TABLE hr_contracts ADD KEY idx_hr_contract_job_title (job_title_id);
ALTER TABLE hr_contracts ADD CONSTRAINT fk_hr_contract_job_title FOREIGN KEY (job_title_id) REFERENCES hr_job_titles(id) ON DELETE SET NULL;

INSERT IGNORE INTO hr_job_titles (title, sort_order) VALUES
    ('کارمەند', 10),
    ('یاریدەدەری دکتۆر', 20),
    ('سکرتێر', 30),
    ('ژمێریار', 40),
    ('پاککەرەوە', 50),
    ('دکتۆر', 60);

INSERT IGNORE INTO hr_job_titles (title) SELECT DISTINCT TRIM(position) FROM hr_contracts WHERE TRIM(COALESCE(position, '')) <> '';
INSERT IGNORE INTO hr_job_titles (title) SELECT DISTINCT TRIM(position) FROM hr_employees WHERE TRIM(COALESCE(position, '')) <> '';

UPDATE hr_contracts c JOIN hr_job_titles t ON t.title = TRIM(c.position)
   SET c.job_title_id = t.id, c.updated_at = c.updated_at
 WHERE c.job_title_id IS NULL;
