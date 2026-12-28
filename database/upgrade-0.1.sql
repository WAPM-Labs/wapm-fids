ALTER TABLE ce_users ADD pending TINYINT NOT NULL DEFAULT 0, ADD session_version INT NOT NULL DEFAULT 1;
CREATE TABLE ce_policy (id INT PRIMARY KEY, registration ENUM('disabled','approval','open') NOT NULL DEFAULT 'disabled') ENGINE=InnoDB;
INSERT INTO ce_policy VALUES(1,'disabled');
