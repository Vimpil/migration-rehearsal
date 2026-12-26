-- A club that lends tools to its members. Invented for this project.
CREATE TABLE members (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    email VARCHAR(120) NOT NULL,
    phone VARCHAR(40) NULL,
    joined DATETIME NOT NULL
);

CREATE TABLE tools (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    label VARCHAR(60) NOT NULL,
    status ENUM('free', 'lent', 'broken', 'lost') NOT NULL DEFAULT 'free',
    price DECIMAL(10, 4) NOT NULL,
    remark VARCHAR(200) NULL
);

CREATE TABLE loans (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    tool_id INT UNSIGNED NOT NULL,
    member_id INT UNSIGNED NOT NULL,
    lent_at DATETIME NOT NULL,
    returned_at DATETIME NULL,
    FOREIGN KEY (tool_id) REFERENCES tools (id),
    FOREIGN KEY (member_id) REFERENCES members (id)
);
