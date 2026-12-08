CREATE TABLE IF NOT EXISTS `#__googleauth_identities` (
  `user_id` int unsigned NOT NULL,
  `google_sub` varchar(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `consent_record` text NOT NULL,
  `welcome_count` int unsigned NOT NULL DEFAULT 0,
  `legacy_user` tinyint unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`user_id`),
  UNIQUE KEY `idx_googleauth_sub` (`google_sub`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;
