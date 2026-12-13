/*
 * سەرچاوە مرۆییەکان — گرێبەستی کارکردن (hr/employee.php › گرێبەستەکان).
 *
 * hr_contract_templates: the contract's wording — the first party (the clinic
 * or its doctor), the opening line and the numbered clauses (a JSON list),
 * with placeholders such as {position} and {salary} that each contract fills.
 * The default one is made, with the clinic's own contract word for word, the
 * first time it is needed (classes/HrContract.php), so its Kurdish text is
 * kept out of this file.
 *
 * hr_contracts: one row per contract of an employee — its own copy of the
 * wording (edited freely, the template stays as it was), the two parties,
 * the post, the pay, the term (annual, monthly or by dates) and its state.
 * A renewal is a new row pointing at the one it continues (renewed_from_id),
 * so an employee's contracts read as a history.
 *
 * Two keys, closed by default for every role (admins hold every key): a
 * contract carries the salary, so it is not part of hr.employees.view.
 */

CREATE TABLE IF NOT EXISTS hr_contract_templates (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    name          VARCHAR(150) NOT NULL,
    title         VARCHAR(150) NOT NULL,
    party1_name   VARCHAR(150) NULL,
    party1_mobile VARCHAR(30)  NULL,
    party1_id_no  VARCHAR(50)  NULL,
    intro         VARCHAR(255) NULL,
    clauses       MEDIUMTEXT   NOT NULL,
    show_meta     TINYINT(1)   NOT NULL DEFAULT 0,
    is_default    TINYINT(1)   NOT NULL DEFAULT 0,
    created_by    INT          NULL,
    updated_by    INT          NULL,
    created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    TIMESTAMP    NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hr_contracts (
    id                    INT AUTO_INCREMENT PRIMARY KEY,
    contract_no           VARCHAR(30)   NOT NULL,
    employee_id           INT           NOT NULL,
    template_id           INT           NULL,
    status                VARCHAR(20)   NOT NULL DEFAULT 'draft',
    title                 VARCHAR(150)  NOT NULL,
    party1_name           VARCHAR(150)  NULL,
    party1_mobile         VARCHAR(30)   NULL,
    party1_id_no          VARCHAR(50)   NULL,
    party2_name           VARCHAR(150)  NULL,
    party2_mobile         VARCHAR(30)   NULL,
    party2_id_no          VARCHAR(50)   NULL,
    position              VARCHAR(150)  NULL,
    salary                DECIMAL(12,2) NULL,
    hours                 DECIMAL(7,2)  NULL,
    hourly_rate           DECIMAL(10,2) NULL,
    percent               DECIMAL(5,2)  NULL,
    notice_months         INT           NULL,
    renewal_notice_months INT           NULL,
    duration_type         VARCHAR(10)   NOT NULL DEFAULT 'annual',
    duration_months       INT           NULL,
    start_date            DATE          NOT NULL,
    end_date              DATE          NOT NULL,
    intro                 VARCHAR(255)  NULL,
    clauses               MEDIUMTEXT    NOT NULL,
    show_meta             TINYINT(1)    NOT NULL DEFAULT 0,
    signed_at             DATE          NULL,
    renewed_from_id       INT           NULL,
    terminated_at         DATE          NULL,
    termination_reason    VARCHAR(255)  NULL,
    notes                 TEXT          NULL,
    created_by            INT           NULL,
    updated_by            INT           NULL,
    created_at            TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at            TIMESTAMP     NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hr_contract_no (contract_no),
    KEY idx_hr_contract_employee (employee_id, start_date),
    KEY idx_hr_contract_end (status, end_date),
    CONSTRAINT fk_hr_contract_employee FOREIGN KEY (employee_id) REFERENCES hr_employees(id) ON DELETE CASCADE,
    CONSTRAINT fk_hr_contract_template FOREIGN KEY (template_id) REFERENCES hr_contract_templates(id) ON DELETE SET NULL,
    CONSTRAINT fk_hr_contract_renewed FOREIGN KEY (renewed_from_id) REFERENCES hr_contracts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO permission_definitions (permission_key, permission_name, permission_name_ku, category, description) VALUES
    ('hr.contracts.view',   'View Employee Contracts',   'بینینی گرێبەستی کارمەندان',             'hr', 'Employment contracts, their terms and their PDF'),
    ('hr.contracts.manage', 'Manage Employee Contracts', 'دروستکردن و نوێکردنەوەی گرێبەستەکان',  'hr', 'Write, edit, renew and end contracts, and edit the contract wording');

INSERT IGNORE INTO role_permissions (role, permission_key, is_allowed) VALUES
    ('accountant',      'hr.contracts.view',   0),
    ('accountant',      'hr.contracts.manage', 0),
    ('receptionist',    'hr.contracts.view',   0),
    ('receptionist',    'hr.contracts.manage', 0),
    ('doctor',          'hr.contracts.view',   0),
    ('doctor',          'hr.contracts.manage', 0),
    ('xray_department', 'hr.contracts.view',   0),
    ('xray_department', 'hr.contracts.manage', 0);
