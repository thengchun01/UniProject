-- Run once in the active PSM database. Safe to rerun.
CREATE TABLE IF NOT EXISTS studio_token_ledger (
 user_id INT NOT NULL, event_key VARCHAR(150) NOT NULL, amount INT NOT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(user_id,event_key),
 FOREIGN KEY(user_id) REFERENCES users(user_id) ON DELETE CASCADE
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS studio_unlocks (
 user_id INT NOT NULL, item_type VARCHAR(12) NOT NULL, item_key VARCHAR(64) NOT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(user_id,item_type,item_key),
 FOREIGN KEY(user_id) REFERENCES users(user_id) ON DELETE CASCADE
) ENGINE=InnoDB;
INSERT IGNORE INTO studio_token_ledger(user_id,event_key,amount)
 SELECT DISTINCT p.user_id,CONCAT('tutorial:',p.section_id),10 FROM user_progress p
 JOIN tutorial_section s ON s.section_id=p.section_id WHERE p.is_completed=1;
