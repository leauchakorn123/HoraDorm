-- ระบบแจ้งเตือนแบบ push และจำการเข้าสู่ระบบ
CREATE TABLE push_subscriptions (
    SubscriptionID INT AUTO_INCREMENT PRIMARY KEY,
    EndpointHash CHAR(64) NOT NULL,
    Endpoint VARCHAR(1000) NOT NULL,
    P256dh VARCHAR(100) NOT NULL,
    Auth VARCHAR(40) NOT NULL,
    Role ENUM('Tenant', 'Admin') NOT NULL,
    OwnerID INT NOT NULL,
    LoginKey VARCHAR(24) NOT NULL DEFAULT '',
    PassStamp CHAR(16) NOT NULL,
    CreatedAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UpdatedAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    LastSentAt DATETIME NULL,
    UNIQUE KEY uq_push_endpoint (EndpointHash),
    KEY idx_push_owner (Role, OwnerID),
    KEY idx_push_login (LoginKey)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE remember_tokens (
    Selector CHAR(24) NOT NULL PRIMARY KEY,
    ValidatorHash CHAR(64) NOT NULL,
    Role ENUM('Tenant', 'Admin') NOT NULL,
    OwnerID INT NOT NULL,
    PassStamp CHAR(16) NOT NULL,
    CreatedAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ExpiresAt DATETIME NOT NULL,
    KEY idx_remember_owner (Role, OwnerID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

ALTER TABLE announcements ADD NotifiedAt DATETIME NULL;
UPDATE announcements SET NotifiedAt = PublishAt WHERE PublishAt <= NOW();
ALTER TABLE bills ADD Reminded TINYINT NOT NULL DEFAULT 0;
