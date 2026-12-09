-- Custom tutorials are separate from tutorial_topic/tutorial_section and Studio rewards.
CREATE TABLE IF NOT EXISTS custom_tutorials (
    custom_tutorial_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    owner_id INT NOT NULL,
    title VARCHAR(120) NOT NULL,
    description VARCHAR(500) NOT NULL DEFAULT '',
    audience ENUM('ALL','ASSIGNED') NOT NULL,
    status ENUM('DRAFT','PUBLISHED') NOT NULL DEFAULT 'DRAFT',
    blocks_json LONGTEXT NOT NULL,
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_custom_owner (owner_id,status),
    KEY idx_custom_published (status,audience),
    CONSTRAINT fk_custom_tutorial_owner FOREIGN KEY (owner_id) REFERENCES users(user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS custom_tutorial_progress (
    custom_tutorial_id INT NOT NULL,
    user_id INT NOT NULL,
    revision INT UNSIGNED NOT NULL,
    completed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(custom_tutorial_id,user_id),
    KEY idx_custom_progress_user (user_id),
    CONSTRAINT fk_custom_progress_lesson FOREIGN KEY(custom_tutorial_id) REFERENCES custom_tutorials(custom_tutorial_id) ON DELETE CASCADE,
    CONSTRAINT fk_custom_progress_user FOREIGN KEY(user_id) REFERENCES users(user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Images are stored privately and served through a role-checked PHP endpoint.
CREATE TABLE IF NOT EXISTS custom_tutorial_images (
    image_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    custom_tutorial_id INT NOT NULL,
    mime_type VARCHAR(40) NOT NULL,
    image_data MEDIUMBLOB NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_custom_image_tutorial (custom_tutorial_id),
    CONSTRAINT fk_custom_image_tutorial FOREIGN KEY (custom_tutorial_id) REFERENCES custom_tutorials(custom_tutorial_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Optional lesson ordering, safe to re-import on existing installations.
ALTER TABLE custom_tutorials ADD COLUMN IF NOT EXISTS order_index INT UNSIGNED NOT NULL DEFAULT 0;
