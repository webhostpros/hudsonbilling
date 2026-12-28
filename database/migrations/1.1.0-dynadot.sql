-- Room for more than one registrar. Dynadot signs its requests with a second key.
ALTER TABLE `domain_provider_settings` ADD COLUMN `encrypted_secret` text DEFAULT NULL AFTER `encrypted_token`;
INSERT IGNORE INTO `domain_provider_settings` (`id`,`provider`,`active`) VALUES (2,'dynadot',0);
