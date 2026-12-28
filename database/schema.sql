-- HudsonBilling database. Loaded once by the installer.
SET FOREIGN_KEY_CHECKS=0;

CREATE TABLE `account_checkins` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `mood` enum('great','good','meh','frustrated') NOT NULL,
  `note` varchar(500) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `account_checkins_user_created_index` (`user_id`,`created_at`),
  CONSTRAINT `account_checkins_user_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `account_task_dismissals` (
  `user_id` bigint(20) unsigned NOT NULL,
  `task_key` varchar(80) NOT NULL,
  `dismissed_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`user_id`,`task_key`),
  CONSTRAINT `account_task_dismissals_user_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `announcements` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `title` varchar(180) NOT NULL,
  `slug` varchar(190) NOT NULL,
  `body_html` longtext NOT NULL,
  `published` tinyint(1) NOT NULL DEFAULT 0,
  `published_at` datetime DEFAULT NULL,
  `source_system` varchar(40) DEFAULT NULL,
  `source_id` varchar(100) DEFAULT NULL,
  `created_by_admin_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `announcements_source_unique` (`source_system`,`source_id`),
  KEY `announcements_public_feed` (`published`,`published_at`,`id`),
  KEY `announcements_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `automation_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `event_key` varchar(190) NOT NULL,
  `event_type` varchar(80) NOT NULL,
  `object_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `automation_events_key_unique` (`event_key`),
  KEY `automation_events_type_created_index` (`event_type`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `automation_runs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `job_type` enum('nightly','monitor') NOT NULL,
  `status` enum('running','success','warning','failed') NOT NULL DEFAULT 'running',
  `started_at` datetime NOT NULL DEFAULT current_timestamp(),
  `finished_at` datetime DEFAULT NULL,
  `summary` varchar(255) DEFAULT NULL,
  `details_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`details_json`)),
  PRIMARY KEY (`id`),
  KEY `automation_runs_job_started_index` (`job_type`,`started_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `automation_settings` (
  `id` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `settings_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`settings_json`)),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `billing_profiles` (
  `user_id` bigint(20) unsigned NOT NULL,
  `company` varchar(190) DEFAULT NULL,
  `phone` varchar(50) NOT NULL,
  `address1` varchar(190) NOT NULL,
  `address2` varchar(190) DEFAULT NULL,
  `city` varchar(100) NOT NULL,
  `state_province` varchar(100) NOT NULL,
  `postal_code` varchar(30) NOT NULL,
  `country_code` char(2) NOT NULL DEFAULT 'US',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`user_id`),
  CONSTRAINT `billing_profiles_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `blocked_domains` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `domain_name` varchar(253) NOT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `blocked_domains_name_unique` (`domain_name`),
  KEY `blocked_domains_admin_fk` (`created_by`),
  CONSTRAINT `blocked_domains_admin_fk` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `customer_number_sequence` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `dns_zones` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `domain_id` bigint(20) unsigned NOT NULL,
  `provider` varchar(40) NOT NULL DEFAULT 'powerdns',
  `provider_zone_id` varchar(253) DEFAULT NULL,
  `status` enum('pending','active','error') NOT NULL DEFAULT 'pending',
  `last_validated_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `domain_id` (`domain_id`),
  UNIQUE KEY `provider` (`provider`,`provider_zone_id`),
  CONSTRAINT `dns_zones_domain_fk` FOREIGN KEY (`domain_id`) REFERENCES `domains` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `domain_change_history` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `domain_id` bigint(20) unsigned NOT NULL,
  `actor_user_id` bigint(20) unsigned DEFAULT NULL,
  `actor_role` enum('customer','admin','system') NOT NULL,
  `action` varchar(100) NOT NULL,
  `previous_value` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`previous_value`)),
  `new_value` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`new_value`)),
  `provider` varchar(40) NOT NULL,
  `provider_request_id` varchar(190) DEFAULT NULL,
  `result` enum('success','failed','pending') NOT NULL,
  `failure_reason` varchar(500) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `domain_id` (`domain_id`,`created_at`),
  KEY `dch_user_fk` (`actor_user_id`),
  CONSTRAINT `dch_domain_fk` FOREIGN KEY (`domain_id`) REFERENCES `domains` (`id`) ON DELETE CASCADE,
  CONSTRAINT `dch_user_fk` FOREIGN KEY (`actor_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `domain_contacts` (
  `domain_id` bigint(20) unsigned NOT NULL,
  `first_name` varchar(100) NOT NULL,
  `last_name` varchar(100) NOT NULL,
  `organization` varchar(190) DEFAULT NULL,
  `email` varchar(190) NOT NULL,
  `phone` varchar(50) NOT NULL,
  `address1` varchar(190) NOT NULL,
  `address2` varchar(190) DEFAULT NULL,
  `city` varchar(100) NOT NULL,
  `state_province` varchar(100) NOT NULL,
  `postal_code` varchar(30) NOT NULL,
  `country_code` char(2) NOT NULL DEFAULT 'US',
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`domain_id`),
  CONSTRAINT `domain_contacts_domain_fk` FOREIGN KEY (`domain_id`) REFERENCES `domains` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `domain_hosting_links` (
  `domain_id` bigint(20) unsigned NOT NULL,
  `hosting_account_id` bigint(20) unsigned NOT NULL,
  `is_primary` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`domain_id`,`hosting_account_id`),
  KEY `dhl_hosting_fk` (`hosting_account_id`),
  CONSTRAINT `dhl_domain_fk` FOREIGN KEY (`domain_id`) REFERENCES `domains` (`id`) ON DELETE CASCADE,
  CONSTRAINT `dhl_hosting_fk` FOREIGN KEY (`hosting_account_id`) REFERENCES `hosting_accounts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `domain_notification_log` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `domain_id` bigint(20) unsigned DEFAULT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `event_type` varchar(100) NOT NULL,
  `recipient` varchar(190) NOT NULL,
  `subject` varchar(190) NOT NULL,
  `delivery_status` enum('sent','failed') NOT NULL,
  `error_message` varchar(300) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `notification_event` (`event_type`,`created_at`),
  KEY `notification_domain` (`domain_id`,`created_at`),
  KEY `domain_notifications_user_fk` (`user_id`),
  CONSTRAINT `domain_notifications_domain_fk` FOREIGN KEY (`domain_id`) REFERENCES `domains` (`id`) ON DELETE SET NULL,
  CONSTRAINT `domain_notifications_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `domain_orders` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned DEFAULT NULL,
  `domain_id` bigint(20) unsigned DEFAULT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `order_type` enum('registration','transfer','renewal','privacy') NOT NULL,
  `status` enum('quoted','pending_payment','pending_admin_approval','processing','complete','failed','cancelled') NOT NULL DEFAULT 'quoted',
  `idempotency_key` char(64) NOT NULL,
  `enom_cost` decimal(10,2) DEFAULT NULL,
  `calculated_retail` decimal(10,2) DEFAULT NULL,
  `customer_price` decimal(10,2) NOT NULL,
  `markup` decimal(10,2) DEFAULT NULL,
  `is_premium` tinyint(1) NOT NULL DEFAULT 0,
  `premium_price_verified` tinyint(1) NOT NULL DEFAULT 0,
  `customer_premium_approved_at` datetime DEFAULT NULL,
  `price_retrieved_at` datetime DEFAULT NULL,
  `stripe_payment_reference` varchar(190) DEFAULT NULL,
  `provider_request_id` varchar(190) DEFAULT NULL,
  `failure_reason` varchar(500) DEFAULT NULL,
  `encrypted_auth_code` text DEFAULT NULL,
  `years` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `privacy_selected` tinyint(1) NOT NULL DEFAULT 0,
  `end_user_ip` varchar(45) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `idempotency_key` (`idempotency_key`),
  KEY `status` (`status`,`created_at`),
  KEY `domain_orders_domain_fk` (`domain_id`),
  KEY `domain_orders_user_fk` (`user_id`),
  KEY `domain_orders_order_index` (`order_id`),
  CONSTRAINT `domain_orders_domain_fk` FOREIGN KEY (`domain_id`) REFERENCES `domains` (`id`) ON DELETE SET NULL,
  CONSTRAINT `domain_orders_order_fk` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE SET NULL,
  CONSTRAINT `domain_orders_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `domain_prices` (
  `tld` varchar(20) NOT NULL,
  `enom_registration_cost` decimal(10,2) DEFAULT NULL,
  `enom_transfer_cost` decimal(10,2) DEFAULT NULL,
  `enom_renewal_cost` decimal(10,2) DEFAULT NULL,
  `registration_price` decimal(10,2) NOT NULL,
  `transfer_price` decimal(10,2) NOT NULL,
  `renewal_price` decimal(10,2) NOT NULL,
  `privacy_price` decimal(10,2) NOT NULL DEFAULT 5.00,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `synced_at` datetime DEFAULT NULL,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`tld`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `domain_provider_settings` (
  `id` tinyint(3) unsigned NOT NULL,
  `provider` varchar(40) NOT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 0,
  `username` varchar(190) DEFAULT NULL,
  `encrypted_token` text DEFAULT NULL,
  `encrypted_secret` text DEFAULT NULL,
  `test_mode` tinyint(1) NOT NULL DEFAULT 0,
  `disable_irtp` tinyint(1) NOT NULL DEFAULT 0,
  `use_default_nameservers` tinyint(1) NOT NULL DEFAULT 0,
  `never_send_privacy` tinyint(1) NOT NULL DEFAULT 1,
  `require_admin_approval` tinyint(1) NOT NULL DEFAULT 1,
  `last_test_status` varchar(40) DEFAULT NULL,
  `last_test_message` varchar(500) DEFAULT NULL,
  `last_test_at` datetime DEFAULT NULL,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `domain_service_requests` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `domain_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `request_type` enum('transfer_code','nameservers','whois','privacy') NOT NULL,
  `status` enum('pending','approved','completed','rejected','failed') NOT NULL DEFAULT 'pending',
  `payload_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`payload_json`)),
  `encrypted_result` text DEFAULT NULL,
  `valid_at` datetime DEFAULT NULL,
  `expires_at` datetime DEFAULT NULL,
  `admin_user_id` bigint(20) unsigned DEFAULT NULL,
  `admin_note` varchar(500) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `request_queue` (`status`,`request_type`,`created_at`),
  KEY `request_user` (`user_id`,`created_at`),
  KEY `domain_requests_domain_fk` (`domain_id`),
  KEY `domain_requests_admin_fk` (`admin_user_id`),
  CONSTRAINT `domain_requests_admin_fk` FOREIGN KEY (`admin_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `domain_requests_domain_fk` FOREIGN KEY (`domain_id`) REFERENCES `domains` (`id`) ON DELETE CASCADE,
  CONSTRAINT `domain_requests_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `domains` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `domain_name` varchar(253) NOT NULL,
  `registration_relationship` enum('registered','transferred','external') NOT NULL DEFAULT 'external',
  `registrar_provider` varchar(40) DEFAULT NULL,
  `registrar_domain_id` varchar(190) DEFAULT NULL,
  `registration_status` enum('none','pending_admin_approval','pending','active','failed','action_required','transferring') NOT NULL DEFAULT 'none',
  `dns_status` enum('pending_delegation','active','error') NOT NULL DEFAULT 'pending_delegation',
  `payment_status` enum('not_required','pending','paid','past_due','failed','refunded') NOT NULL DEFAULT 'not_required',
  `registrar_renewal_status` enum('not_due','pending_payment','submitted','renewed','failed','action_required') NOT NULL DEFAULT 'not_due',
  `actual_expiration_date` date DEFAULT NULL,
  `renewal_due_date` date DEFAULT NULL,
  `auto_renew` tinyint(1) NOT NULL DEFAULT 1,
  `registrar_locked` tinyint(1) DEFAULT NULL,
  `nameservers_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`nameservers_json`)),
  `privacy_selected` tinyint(1) NOT NULL DEFAULT 0,
  `privacy_billing_status` enum('not_selected','pending','paid','past_due','cancelled') NOT NULL DEFAULT 'not_selected',
  `privacy_verified_status` enum('unknown','active','inactive','unavailable','issue') NOT NULL DEFAULT 'unknown',
  `privacy_period_start` date DEFAULT NULL,
  `privacy_period_end` date DEFAULT NULL,
  `last_registrar_sync_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `domain_name` (`domain_name`),
  KEY `user_id` (`user_id`,`registration_status`),
  CONSTRAINT `domains_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `download_categories` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `parent_id` bigint(20) unsigned DEFAULT NULL,
  `name` varchar(160) NOT NULL,
  `description` varchar(500) DEFAULT NULL,
  `hidden` tinyint(1) NOT NULL DEFAULT 0,
  `display_order` varchar(32) NOT NULL DEFAULT '0',
  `source_system` varchar(40) DEFAULT NULL,
  `source_id` varchar(100) DEFAULT NULL,
  `source_parent_id` varchar(100) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `download_categories_source_unique` (`source_system`,`source_id`),
  KEY `download_categories_parent` (`parent_id`,`hidden`,`display_order`,`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `download_service_plans` (
  `download_id` bigint(20) unsigned NOT NULL,
  `service_plan_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`download_id`,`service_plan_id`),
  KEY `download_service_plans_plan` (`service_plan_id`,`download_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `downloads` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `category_id` bigint(20) unsigned NOT NULL,
  `title` varchar(220) NOT NULL,
  `description` text DEFAULT NULL,
  `original_name` varchar(255) NOT NULL,
  `storage_name` varchar(100) NOT NULL,
  `mime_type` varchar(160) NOT NULL,
  `file_extension` varchar(20) NOT NULL,
  `file_size` bigint(20) unsigned NOT NULL DEFAULT 0,
  `file_hash` char(64) NOT NULL,
  `hidden` tinyint(1) NOT NULL DEFAULT 0,
  `download_count` bigint(20) unsigned NOT NULL DEFAULT 0,
  `display_order` varchar(32) NOT NULL DEFAULT '0',
  `source_system` varchar(40) DEFAULT NULL,
  `source_id` varchar(100) DEFAULT NULL,
  `source_category_id` varchar(100) DEFAULT NULL,
  `created_by_admin_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `downloads_storage_unique` (`storage_name`),
  UNIQUE KEY `downloads_source_unique` (`source_system`,`source_id`),
  KEY `downloads_category` (`category_id`,`hidden`,`display_order`,`title`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `email_verification_tokens` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `token_hash` char(64) NOT NULL,
  `expires_at` datetime NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `email_verification_tokens_hash_unique` (`token_hash`),
  KEY `email_verification_tokens_user_expires_index` (`user_id`,`expires_at`),
  CONSTRAINT `email_verification_tokens_user_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `external_servers` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `server_type` enum('hudsonpanel','virtualizor') NOT NULL,
  `name` varchar(120) NOT NULL,
  `api_url` varchar(255) NOT NULL,
  `panel_url` varchar(255) DEFAULT NULL,
  `encrypted_api_key` text DEFAULT NULL,
  `encrypted_api_secret` text DEFAULT NULL,
  `priority` smallint(5) unsigned NOT NULL DEFAULT 100,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `connection_status` enum('untested','connected','error') NOT NULL DEFAULT 'untested',
  `remote_account_count` int(10) unsigned DEFAULT NULL,
  `last_checked_at` datetime DEFAULT NULL,
  `last_error` varchar(500) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `external_servers_type_priority` (`server_type`,`active`,`priority`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `help_ticket_replies` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `ticket_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `author_role` enum('customer','admin','system','email') NOT NULL,
  `is_note` tinyint(1) NOT NULL DEFAULT 0,
  `sender_name` varchar(160) DEFAULT NULL,
  `sender_email` varchar(190) DEFAULT NULL,
  `message` text NOT NULL,
  `source_system` varchar(40) DEFAULT NULL,
  `source_id` varchar(190) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `edited_at` datetime DEFAULT NULL,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `help_ticket_replies_source_unique` (`source_system`,`source_id`),
  KEY `help_ticket_replies_ticket_created_index` (`ticket_id`,`created_at`),
  KEY `help_ticket_replies_user_foreign` (`user_id`),
  CONSTRAINT `help_ticket_replies_ticket_foreign` FOREIGN KEY (`ticket_id`) REFERENCES `help_tickets` (`id`) ON DELETE CASCADE,
  CONSTRAINT `help_ticket_replies_user_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `help_tickets` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `subject` varchar(180) NOT NULL,
  `category` varchar(80) NOT NULL DEFAULT 'General',
  `department_id` bigint(20) unsigned DEFAULT NULL,
  `priority` enum('low','medium','high') NOT NULL DEFAULT 'medium',
  `assigned_admin_id` bigint(20) unsigned DEFAULT NULL,
  `service_order_id` bigint(20) unsigned DEFAULT NULL,
  `pinned` tinyint(1) NOT NULL DEFAULT 0,
  `prevent_client_closure` tinyint(1) NOT NULL DEFAULT 0,
  `source_system` varchar(40) DEFAULT NULL,
  `source_id` varchar(100) DEFAULT NULL,
  `source_number` varchar(100) DEFAULT NULL,
  `first_staff_reply_at` datetime DEFAULT NULL,
  `closed_at` datetime DEFAULT NULL,
  `status` enum('open','answered','customer_reply','on_hold','in_progress','closed') NOT NULL DEFAULT 'open',
  `last_reply_by` enum('customer','admin') NOT NULL DEFAULT 'customer',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `help_tickets_source_unique` (`source_system`,`source_id`),
  KEY `help_tickets_user_updated_index` (`user_id`,`updated_at`),
  KEY `help_tickets_status_updated_index` (`status`,`updated_at`),
  KEY `help_tickets_queue` (`status`,`department_id`,`priority`,`updated_at`),
  KEY `help_tickets_assignee` (`assigned_admin_id`,`status`,`updated_at`),
  KEY `help_tickets_service` (`service_order_id`),
  CONSTRAINT `help_tickets_user_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `hosting_accounts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `service_order_id` bigint(20) unsigned DEFAULT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `server_id` bigint(20) unsigned DEFAULT NULL,
  `external_server_id` bigint(20) unsigned DEFAULT NULL,
  `provider` varchar(40) NOT NULL DEFAULT 'hudsonpanel',
  `provider_account_id` varchar(100) DEFAULT NULL,
  `service_name` varchar(190) NOT NULL,
  `primary_domain` varchar(253) DEFAULT NULL,
  `system_username` varchar(64) DEFAULT NULL,
  `plan_code` varchar(80) DEFAULT NULL,
  `domain_limit` smallint(5) unsigned DEFAULT NULL,
  `status` enum('pending','active','past_due','suspended','cancelled') NOT NULL DEFAULT 'pending',
  `provisioning_error` varchar(500) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `hosting_accounts_service_order_unique` (`service_order_id`),
  UNIQUE KEY `hosting_accounts_provider_account_unique` (`provider`,`provider_account_id`),
  KEY `user_id` (`user_id`,`status`),
  KEY `hosting_accounts_server_fk` (`server_id`),
  KEY `hosting_accounts_external_server_idx` (`external_server_id`),
  CONSTRAINT `hosting_accounts_external_server_fk` FOREIGN KEY (`external_server_id`) REFERENCES `external_servers` (`id`) ON DELETE SET NULL,
  CONSTRAINT `hosting_accounts_server_fk` FOREIGN KEY (`server_id`) REFERENCES `hosting_servers` (`id`) ON DELETE SET NULL,
  CONSTRAINT `hosting_accounts_service_order_fk` FOREIGN KEY (`service_order_id`) REFERENCES `service_orders` (`id`) ON DELETE SET NULL,
  CONSTRAINT `hosting_accounts_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `hosting_plan_mappings` (
  `service_plan_id` bigint(20) unsigned NOT NULL,
  `external_server_id` bigint(20) unsigned NOT NULL,
  `provider_plan_code` varchar(120) NOT NULL,
  `provider_plan_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`service_plan_id`),
  KEY `hosting_plan_mappings_server_idx` (`external_server_id`),
  CONSTRAINT `hosting_plan_mappings_plan_fk` FOREIGN KEY (`service_plan_id`) REFERENCES `service_plans` (`id`) ON DELETE CASCADE,
  CONSTRAINT `hosting_plan_mappings_server_fk` FOREIGN KEY (`external_server_id`) REFERENCES `external_servers` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `hosting_servers` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `hostname` varchar(190) NOT NULL,
  `primary_ipv4` varchar(45) DEFAULT NULL,
  `status` enum('active','inactive') NOT NULL DEFAULT 'active',
  PRIMARY KEY (`id`),
  UNIQUE KEY `hostname` (`hostname`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `invoice_product_links` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `product_type` enum('service','domain') NOT NULL,
  `product_id` bigint(20) unsigned NOT NULL,
  `is_renewal` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `invoice_product_order_unique` (`order_id`),
  KEY `invoice_product_lookup` (`product_type`,`product_id`),
  KEY `invoice_product_user` (`user_id`),
  CONSTRAINT `invoice_product_order_fk` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `invoice_product_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `knowledgebase_article_categories` (
  `article_id` bigint(20) unsigned NOT NULL,
  `category_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`article_id`,`category_id`),
  KEY `knowledgebase_article_categories_category` (`category_id`,`article_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `knowledgebase_article_tags` (
  `article_id` bigint(20) unsigned NOT NULL,
  `tag_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`article_id`,`tag_id`),
  KEY `knowledgebase_article_tags_tag` (`tag_id`,`article_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `knowledgebase_articles` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `title` varchar(220) NOT NULL,
  `slug` varchar(240) NOT NULL,
  `body_html` longtext NOT NULL,
  `display_order` varchar(32) NOT NULL DEFAULT '0',
  `private` tinyint(1) NOT NULL DEFAULT 0,
  `views` bigint(20) unsigned NOT NULL DEFAULT 0,
  `votes_for` bigint(20) unsigned NOT NULL DEFAULT 0,
  `votes_total` bigint(20) unsigned NOT NULL DEFAULT 0,
  `source_system` varchar(40) DEFAULT NULL,
  `source_id` varchar(100) DEFAULT NULL,
  `source_parent_id` varchar(100) DEFAULT NULL,
  `source_language` varchar(30) DEFAULT NULL,
  `created_by_admin_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `knowledgebase_articles_source_unique` (`source_system`,`source_id`),
  KEY `knowledgebase_articles_order` (`display_order`,`title`),
  KEY `knowledgebase_articles_private` (`private`,`views`),
  KEY `knowledgebase_articles_slug` (`slug`),
  FULLTEXT KEY `knowledgebase_articles_search` (`title`,`body_html`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `knowledgebase_categories` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `parent_id` bigint(20) unsigned DEFAULT NULL,
  `name` varchar(160) NOT NULL,
  `slug` varchar(190) NOT NULL,
  `description` varchar(500) DEFAULT NULL,
  `hidden` tinyint(1) NOT NULL DEFAULT 0,
  `display_order` varchar(32) NOT NULL DEFAULT '0',
  `source_system` varchar(40) DEFAULT NULL,
  `source_id` varchar(100) DEFAULT NULL,
  `source_parent_id` varchar(100) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `knowledgebase_categories_source_unique` (`source_system`,`source_id`),
  KEY `knowledgebase_categories_parent` (`parent_id`,`hidden`,`display_order`,`name`),
  KEY `knowledgebase_categories_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `knowledgebase_tags` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(80) NOT NULL,
  `slug` varchar(90) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `knowledgebase_tags_name_unique` (`name`),
  UNIQUE KEY `knowledgebase_tags_slug_unique` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `knowledgebase_votes` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `article_id` bigint(20) unsigned NOT NULL,
  `voter_hash` char(64) NOT NULL,
  `helpful` tinyint(1) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `knowledgebase_votes_article_voter` (`article_id`,`voter_hash`),
  KEY `knowledgebase_votes_article` (`article_id`,`helpful`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `network_issues` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `issue_text` text NOT NULL,
  `estimated_time` varchar(160) NOT NULL,
  `created_by_admin_id` bigint(20) unsigned DEFAULT NULL,
  `closed_by_admin_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `closed_at` datetime DEFAULT NULL,
  `source_system` varchar(40) DEFAULT NULL,
  `source_id` varchar(100) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `network_issues_source_unique` (`source_system`,`source_id`),
  KEY `network_issues_status` (`closed_at`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `order_history` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned NOT NULL,
  `actor_user_id` bigint(20) unsigned DEFAULT NULL,
  `previous_status` varchar(40) DEFAULT NULL,
  `new_status` varchar(40) NOT NULL,
  `note` varchar(500) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `order_id` (`order_id`,`created_at`),
  KEY `order_history_user_fk` (`actor_user_id`),
  CONSTRAINT `order_history_order_fk` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `order_history_user_fk` FOREIGN KEY (`actor_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `order_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned NOT NULL,
  `product_type` enum('hosting','vps','other','domain_registration','domain_transfer','domain_renewal','domain_privacy','addon','custom_invoice') NOT NULL,
  `product_reference` varchar(190) DEFAULT NULL,
  `description` varchar(190) NOT NULL,
  `quantity` smallint(5) unsigned NOT NULL DEFAULT 1,
  `unit_price` decimal(10,2) NOT NULL,
  `line_total` decimal(10,2) NOT NULL,
  `status` enum('pending','ready','fulfilled','failed','cancelled') NOT NULL DEFAULT 'pending',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `order_id` (`order_id`,`status`),
  KEY `product_type` (`product_type`,`product_reference`),
  CONSTRAINT `order_items_order_fk` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `orders` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_number` varchar(32) NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `status` enum('draft','pending_payment','pending_admin_approval','paid','pending_fulfillment','fulfilled','failed','cancelled','refunded') NOT NULL DEFAULT 'draft',
  `currency` char(3) NOT NULL DEFAULT 'USD',
  `subtotal` decimal(10,2) NOT NULL DEFAULT 0.00,
  `total` decimal(10,2) NOT NULL DEFAULT 0.00,
  `payment_provider` varchar(40) DEFAULT NULL,
  `payment_method` enum('pay_later','paypal') NOT NULL DEFAULT 'pay_later',
  `payment_reference` varchar(190) DEFAULT NULL,
  `failure_reason` varchar(500) DEFAULT NULL,
  `invoice_date` date DEFAULT NULL,
  `due_date` date DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `paid_at` datetime DEFAULT NULL,
  `fulfilled_at` datetime DEFAULT NULL,
  `removed_at` datetime DEFAULT NULL,
  `removed_by` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `order_number` (`order_number`),
  KEY `user_id` (`user_id`,`status`),
  KEY `status` (`status`,`created_at`),
  KEY `orders_removed_at_idx` (`removed_at`),
  KEY `orders_removed_by_fk` (`removed_by`),
  CONSTRAINT `orders_removed_by_fk` FOREIGN KEY (`removed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `orders_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `payment_alerts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `provider` varchar(40) NOT NULL,
  `event_id` varchar(190) NOT NULL,
  `alert_type` varchar(60) NOT NULL,
  `status` varchar(60) NOT NULL,
  `resource_id` varchar(190) DEFAULT NULL,
  `details` varchar(500) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `payment_alert_event` (`provider`,`event_id`),
  KEY `payment_alert_status` (`status`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `payment_methods` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `provider` varchar(40) NOT NULL,
  `provider_customer_id` varchar(190) DEFAULT NULL,
  `vault_token` varchar(190) NOT NULL,
  `method_type` enum('paypal','card') NOT NULL,
  `brand` varchar(40) DEFAULT NULL,
  `last_four` char(4) DEFAULT NULL,
  `expires_at` varchar(10) DEFAULT NULL,
  `status` enum('active','removed','unavailable') NOT NULL DEFAULT 'active',
  `is_default` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `payment_vault_unique` (`provider`,`vault_token`),
  KEY `payment_user_status` (`user_id`,`status`),
  CONSTRAINT `payment_method_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `payment_transactions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned NOT NULL,
  `provider` varchar(40) NOT NULL,
  `provider_order_id` varchar(190) DEFAULT NULL,
  `provider_capture_id` varchar(190) DEFAULT NULL,
  `provider_refund_id` varchar(190) DEFAULT NULL,
  `transaction_type` enum('order_created','capture','refund','renewal','reversal') NOT NULL,
  `status` varchar(40) NOT NULL,
  `amount` decimal(10,2) NOT NULL,
  `currency` char(3) NOT NULL,
  `raw_status` varchar(80) DEFAULT NULL,
  `processed_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `payment_provider_order_type` (`provider`,`provider_order_id`,`transaction_type`),
  UNIQUE KEY `payment_capture_unique` (`provider`,`provider_capture_id`),
  UNIQUE KEY `payment_refund_unique` (`provider`,`provider_refund_id`),
  KEY `payment_order_created` (`order_id`,`created_at`),
  CONSTRAINT `payment_transaction_order_fk` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `paypal_webhook_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `event_id` varchar(190) NOT NULL,
  `event_type` varchar(120) NOT NULL,
  `status` enum('processing','processed','failed') NOT NULL,
  `payload_hash` char(64) NOT NULL,
  `error_message` varchar(500) DEFAULT NULL,
  `received_at` datetime NOT NULL,
  `processed_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `paypal_event_unique` (`event_id`),
  KEY `paypal_event_status` (`status`,`received_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `report_cart_days` (
  `report_day` date NOT NULL,
  `cart_key` char(64) NOT NULL,
  `is_new` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `checkout_started` tinyint(3) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`report_day`,`cart_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `report_carts` (
  `cart_key` char(64) NOT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `items_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`items_json`)),
  `started_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  `checkout_at` datetime DEFAULT NULL,
  `order_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`cart_key`),
  KEY `report_carts_updated` (`updated_at`),
  KEY `report_carts_started` (`started_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `report_tracking_state` (
  `id` tinyint(3) unsigned NOT NULL,
  `started_at` datetime NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `report_visits` (
  `report_day` date NOT NULL,
  `visitor_key` char(64) NOT NULL,
  `page_views` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`report_day`,`visitor_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `service_addon_plans` (
  `addon_id` bigint(20) unsigned NOT NULL,
  `service_plan_id` bigint(20) unsigned NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`addon_id`,`service_plan_id`),
  KEY `service_addon_plans_plan_fk` (`service_plan_id`),
  CONSTRAINT `service_addon_plans_addon_fk` FOREIGN KEY (`addon_id`) REFERENCES `service_addons` (`id`) ON DELETE CASCADE,
  CONSTRAINT `service_addon_plans_plan_fk` FOREIGN KEY (`service_plan_id`) REFERENCES `service_plans` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `service_addons` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `slug` varchar(80) NOT NULL,
  `name` varchar(120) NOT NULL,
  `description` varchar(255) NOT NULL,
  `billing_mode` enum('recurring','one_time') NOT NULL DEFAULT 'recurring',
  `monthly_price` decimal(10,2) NOT NULL DEFAULT 0.00,
  `monthly_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `annual_price` decimal(10,2) NOT NULL DEFAULT 0.00,
  `annual_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `two_year_price` decimal(10,2) NOT NULL DEFAULT 0.00,
  `two_year_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `three_year_price` decimal(10,2) NOT NULL DEFAULT 0.00,
  `three_year_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `four_year_price` decimal(10,2) NOT NULL DEFAULT 0.00,
  `four_year_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `five_year_price` decimal(10,2) NOT NULL DEFAULT 0.00,
  `five_year_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` smallint(5) unsigned NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `service_addons_slug_unique` (`slug`),
  KEY `service_addons_active_sort_index` (`active`,`sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `service_order_addons` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned NOT NULL,
  `service_order_id` bigint(20) unsigned NOT NULL,
  `addon_id` bigint(20) unsigned NOT NULL,
  `billing_term_months` smallint(5) unsigned NOT NULL DEFAULT 1,
  `billing_mode` enum('recurring','one_time') NOT NULL DEFAULT 'recurring',
  `renewal_price` decimal(10,2) DEFAULT NULL,
  `status` enum('pending_payment','pending_admin_approval','active','cancelled') NOT NULL DEFAULT 'pending_payment',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `service_order_addons_order_index` (`order_id`),
  KEY `service_order_addons_service_index` (`service_order_id`,`status`),
  KEY `service_order_addons_addon_fk` (`addon_id`),
  CONSTRAINT `service_order_addons_addon_fk` FOREIGN KEY (`addon_id`) REFERENCES `service_addons` (`id`),
  CONSTRAINT `service_order_addons_order_fk` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `service_order_addons_service_fk` FOREIGN KEY (`service_order_id`) REFERENCES `service_orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `service_orders` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `service_plan_id` bigint(20) unsigned NOT NULL,
  `billing_term_months` smallint(5) unsigned NOT NULL,
  `requested_domain` varchar(253) DEFAULT NULL,
  `website_url` varchar(500) DEFAULT NULL,
  `requested_hostname` varchar(253) DEFAULT NULL,
  `admin_notes` text DEFAULT NULL,
  `never_suspend` tinyint(1) NOT NULL DEFAULT 0,
  `auto_suspend_at` datetime DEFAULT NULL,
  `next_due_date` date DEFAULT NULL,
  `renewal_price` decimal(10,2) DEFAULT NULL,
  `suspended_for_payment` tinyint(1) NOT NULL DEFAULT 0,
  `status` enum('pending_admin_approval','pending_fulfillment','active','suspended','cancelled') NOT NULL DEFAULT 'pending_admin_approval',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `service_orders_order` (`order_id`),
  KEY `service_orders_due` (`status`,`next_due_date`),
  KEY `service_orders_user_status` (`user_id`,`status`),
  KEY `service_orders_plan_fk` (`service_plan_id`),
  CONSTRAINT `service_orders_order_fk` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `service_orders_plan_fk` FOREIGN KEY (`service_plan_id`) REFERENCES `service_plans` (`id`),
  CONSTRAINT `service_orders_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `service_plans` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `slug` varchar(80) NOT NULL,
  `service_type` enum('hosting','vps','other') NOT NULL,
  `name` varchar(120) NOT NULL,
  `description` varchar(255) NOT NULL,
  `website_limit` smallint(5) unsigned DEFAULT NULL,
  `storage_gb` int(10) unsigned DEFAULT NULL,
  `cpu_cores` smallint(5) unsigned DEFAULT NULL,
  `memory_gb` smallint(5) unsigned DEFAULT NULL,
  `bandwidth_gb` int(10) unsigned DEFAULT NULL,
  `features` text DEFAULT NULL,
  `monthly_price` decimal(10,2) NOT NULL,
  `monthly_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `annual_price` decimal(10,2) NOT NULL,
  `annual_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `two_year_price` decimal(10,2) NOT NULL,
  `two_year_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `three_year_price` decimal(10,2) NOT NULL,
  `three_year_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `four_year_price` decimal(10,2) NOT NULL,
  `four_year_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `five_year_price` decimal(10,2) NOT NULL,
  `five_year_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `hidden` tinyint(1) NOT NULL DEFAULT 0,
  `billing_mode` enum('recurring','one_time') NOT NULL DEFAULT 'recurring',
  `sort_order` smallint(5) unsigned NOT NULL DEFAULT 100,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `service_plans_slug_unique` (`slug`),
  KEY `service_plans_active_sort` (`service_type`,`active`,`sort_order`),
  KEY `service_plans_catalog_visibility` (`hidden`,`active`,`sort_order`),
  KEY `service_plans_billing_mode` (`billing_mode`,`active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `signup_verification_notices` (
  `user_id` int(10) unsigned NOT NULL,
  `step` enum('email','text') NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `sent_at` datetime DEFAULT NULL,
  `attempts` int(10) unsigned NOT NULL DEFAULT 0,
  `last_attempt_at` datetime DEFAULT NULL,
  PRIMARY KEY (`user_id`,`step`),
  KEY `pending_notices` (`sent_at`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `sms_opt_outs` (
  `phone` varchar(16) NOT NULL,
  `opted_out_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`phone`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `sms_rate_limits` (
  `bucket_key` char(64) NOT NULL,
  `window_start` bigint(20) NOT NULL,
  `hits` int(10) unsigned NOT NULL,
  PRIMARY KEY (`bucket_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `sms_settings` (
  `id` tinyint(3) unsigned NOT NULL,
  `enabled` tinyint(1) NOT NULL DEFAULT 0,
  `provider` varchar(16) DEFAULT NULL,
  `authorization_enabled` tinyint(1) NOT NULL DEFAULT 0,
  `telnyx_api_key_encrypted` text DEFAULT NULL,
  `telnyx_messaging_profile_id` varchar(80) DEFAULT NULL,
  `telnyx_from_number` varchar(24) DEFAULT NULL,
  `twilio_account_sid` varchar(80) DEFAULT NULL,
  `twilio_auth_token_encrypted` text DEFAULT NULL,
  `twilio_messaging_service_sid` varchar(80) DEFAULT NULL,
  `twilio_from_number` varchar(24) DEFAULT NULL,
  `last_test_status` varchar(16) DEFAULT NULL,
  `last_test_message` varchar(255) DEFAULT NULL,
  `last_test_at` datetime DEFAULT NULL,
  `updated_by` bigint(20) unsigned DEFAULT NULL,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `sms_signup_verifications` (
  `user_id` bigint(20) unsigned NOT NULL,
  `phone` varchar(16) NOT NULL,
  `consent_text` text NOT NULL,
  `consent_at` datetime NOT NULL DEFAULT current_timestamp(),
  `consent_source` varchar(255) NOT NULL,
  `consent_ip` varchar(45) NOT NULL,
  `code_hash` varchar(255) DEFAULT NULL,
  `expires_at` datetime DEFAULT NULL,
  `attempts` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `sent_at` datetime DEFAULT NULL,
  `verified_at` datetime DEFAULT NULL,
  `revoked_at` datetime DEFAULT NULL,
  PRIMARY KEY (`user_id`),
  KEY `sms_phone` (`phone`),
  CONSTRAINT `sms_signup_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `support_departments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(80) NOT NULL,
  `slug` varchar(80) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `email` varchar(190) NOT NULL,
  `visibility` enum('public','clients','hidden') NOT NULL DEFAULT 'clients',
  `allow_email_open` tinyint(1) NOT NULL DEFAULT 1,
  `no_autoresponder` tinyint(1) NOT NULL DEFAULT 0,
  `prevent_client_closure` tinyint(1) NOT NULL DEFAULT 0,
  `default_priority` enum('low','medium','high') NOT NULL DEFAULT 'medium',
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` smallint(5) unsigned NOT NULL DEFAULT 100,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `support_departments_slug_unique` (`slug`),
  UNIQUE KEY `support_departments_email_unique` (`email`),
  KEY `support_departments_active_sort` (`active`,`sort_order`,`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `support_mail_imports` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `department_id` bigint(20) unsigned DEFAULT NULL,
  `ticket_id` bigint(20) unsigned DEFAULT NULL,
  `message_id` varchar(255) DEFAULT NULL,
  `sender_email` varchar(190) DEFAULT NULL,
  `subject` varchar(255) DEFAULT NULL,
  `import_status` enum('accepted','blocked','duplicate','failed') NOT NULL,
  `status_message` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `support_mail_imports_message_unique` (`message_id`),
  KEY `support_mail_imports_status` (`import_status`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `support_predefined_replies` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `title` varchar(80) NOT NULL,
  `message` text NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `support_predefined_title_unique` (`title`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `support_settings` (
  `id` tinyint(3) unsigned NOT NULL,
  `close_answered_after_days` smallint(5) unsigned NOT NULL DEFAULT 7,
  `attachment_max_mb` smallint(5) unsigned NOT NULL DEFAULT 8,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `support_ticket_attachments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `ticket_id` bigint(20) unsigned NOT NULL,
  `reply_id` bigint(20) unsigned NOT NULL,
  `original_name` varchar(255) NOT NULL,
  `storage_name` varchar(255) NOT NULL,
  `mime_type` varchar(120) NOT NULL,
  `file_size` bigint(20) unsigned NOT NULL,
  `source_system` varchar(40) DEFAULT NULL,
  `source_id` varchar(190) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `support_ticket_attachments_storage_unique` (`storage_name`),
  UNIQUE KEY `support_ticket_attachments_source_unique` (`source_system`,`source_id`),
  KEY `support_ticket_attachments_ticket` (`ticket_id`,`reply_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `support_ticket_notes_log` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `ticket_id` bigint(20) unsigned NOT NULL,
  `admin_id` bigint(20) unsigned DEFAULT NULL,
  `action` varchar(80) NOT NULL,
  `details_json` longtext DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `support_ticket_notes_log_ticket` (`ticket_id`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `users` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `customer_number` bigint(20) unsigned DEFAULT NULL,
  `role` enum('customer','admin') NOT NULL DEFAULT 'customer',
  `status` enum('active','pending','cancelled','fraud') NOT NULL DEFAULT 'pending',
  `first_name` varchar(100) NOT NULL,
  `last_name` varchar(100) NOT NULL,
  `company` varchar(190) DEFAULT NULL,
  `email` varchar(190) NOT NULL,
  `alternate_email` varchar(190) DEFAULT NULL,
  `email_verified_at` datetime DEFAULT NULL,
  `phone` varchar(50) DEFAULT NULL,
  `profile_photo` varchar(255) DEFAULT NULL,
  `profile_photo_x` tinyint(3) unsigned NOT NULL DEFAULT 50,
  `profile_photo_y` tinyint(3) unsigned NOT NULL DEFAULT 50,
  `support_pin` char(4) DEFAULT NULL,
  `referral_source` varchar(80) DEFAULT NULL,
  `experience_level` enum('new_to_hosting','some_experience','experienced','dev_level') DEFAULT NULL,
  `account_address1` varchar(190) DEFAULT NULL,
  `account_address2` varchar(190) DEFAULT NULL,
  `account_city` varchar(100) DEFAULT NULL,
  `account_state_province` varchar(100) DEFAULT NULL,
  `account_postal_code` varchar(30) DEFAULT NULL,
  `account_country_code` char(2) DEFAULT NULL,
  `password_hash` varchar(255) NOT NULL,
  `admin_notes` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `last_login_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `users_email_unique` (`email`),
  UNIQUE KEY `users_customer_number_unique` (`customer_number`),
  KEY `users_role_status_index` (`role`,`status`),
  KEY `users_created_at_index` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `vps_credential_access_log` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `vps_service_id` bigint(20) unsigned NOT NULL,
  `actor_user_id` bigint(20) unsigned NOT NULL,
  `action` enum('created','viewed','replaced','cleared','deployed') NOT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `vps_credential_audit` (`vps_service_id`,`created_at`),
  KEY `vps_credential_actor_fk` (`actor_user_id`),
  CONSTRAINT `vps_credential_actor_fk` FOREIGN KEY (`actor_user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `vps_credential_service_fk` FOREIGN KEY (`vps_service_id`) REFERENCES `vps_services` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `vps_plan_mappings` (
  `service_plan_id` bigint(20) unsigned NOT NULL,
  `external_server_id` bigint(20) unsigned NOT NULL,
  `virtualizor_plan_id` int(10) unsigned NOT NULL,
  `virtualizor_os_id` int(10) unsigned NOT NULL,
  `virtualization_type` varchar(20) NOT NULL DEFAULT 'kvm',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`service_plan_id`),
  KEY `vps_plan_mappings_server_idx` (`external_server_id`),
  CONSTRAINT `vps_plan_mappings_plan_fk` FOREIGN KEY (`service_plan_id`) REFERENCES `service_plans` (`id`) ON DELETE CASCADE,
  CONSTRAINT `vps_plan_mappings_server_fk` FOREIGN KEY (`external_server_id`) REFERENCES `external_servers` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `vps_services` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `service_order_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `external_server_id` bigint(20) unsigned DEFAULT NULL,
  `requested_hostname` varchar(190) NOT NULL,
  `hostname` varchar(190) DEFAULT NULL,
  `operating_system` enum('almalinux9','almalinux10','ubuntu24') NOT NULL,
  `control_panel` enum('hudsonpanel','selfmanaged') NOT NULL DEFAULT 'hudsonpanel',
  `root_username` varchar(40) NOT NULL DEFAULT 'root',
  `encrypted_root_password` text DEFAULT NULL,
  `password_cleared_at` datetime DEFAULT NULL,
  `main_ip` varchar(45) DEFAULT NULL,
  `virtualizor_vps_id` varchar(100) DEFAULT NULL,
  `virtualizor_plan_id` int(10) unsigned DEFAULT NULL,
  `virtualizor_os_id` int(10) unsigned DEFAULT NULL,
  `provisioning_notes` text DEFAULT NULL,
  `deployment_started_at` datetime DEFAULT NULL,
  `deployed_at` datetime DEFAULT NULL,
  `deployment_error` varchar(500) DEFAULT NULL,
  `status` enum('provisioning','active','suspended','cancelled') NOT NULL DEFAULT 'provisioning',
  `renewal_date` date DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `vps_service_order_unique` (`service_order_id`),
  UNIQUE KEY `virtualizor_vps_unique` (`virtualizor_vps_id`),
  KEY `vps_owner_status` (`user_id`,`status`),
  KEY `vps_services_external_server_idx` (`external_server_id`),
  CONSTRAINT `vps_service_order_fk` FOREIGN KEY (`service_order_id`) REFERENCES `service_orders` (`id`),
  CONSTRAINT `vps_service_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `vps_services_external_server_fk` FOREIGN KEY (`external_server_id`) REFERENCES `external_servers` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `settings` (
  `setting_key` varchar(80) NOT NULL,
  `setting_value` mediumtext NOT NULL,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `login_attempts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `attempt_key` char(64) NOT NULL,
  `ip_address` varchar(45) NOT NULL DEFAULT '',
  `attempted_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `login_attempts_key` (`attempt_key`,`attempted_at`),
  KEY `login_attempts_ip` (`ip_address`,`attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `password_reset_tokens` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `token_hash` char(64) NOT NULL,
  `expires_at` datetime NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `password_reset_token` (`token_hash`),
  KEY `password_reset_user` (`user_id`),
  CONSTRAINT `password_reset_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `schema_migrations` (
  `migration` varchar(120) NOT NULL,
  `applied_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`migration`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS=1;
