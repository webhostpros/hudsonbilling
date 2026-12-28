-- Starting values. Everything here can be changed in the admin area.
INSERT INTO `sms_settings` (`id`,`enabled`) VALUES (1,0);
INSERT INTO `support_settings` (`id`) VALUES (1);
INSERT INTO `domain_provider_settings` (`id`,`provider`,`active`) VALUES (1,'enom',0),(2,'dynadot',0);
INSERT INTO `report_tracking_state` (`id`,`started_at`) VALUES (1,NOW());
INSERT INTO `domain_prices` (`tld`,`registration_price`,`transfer_price`,`renewal_price`) VALUES
('com',14.95,14.95,14.95),('net',16.95,16.95,16.95),('org',15.95,15.95,15.95),('info',29.95,29.95,29.95),('biz',24.95,24.95,24.95),
('us',11.95,11.95,11.95),('co.uk',10.95,10.95,10.95),('me',26.95,26.95,26.95),('site',36.95,36.95,36.95),('online',42.95,42.95,42.95);
ALTER TABLE `customer_number_sequence` AUTO_INCREMENT=1001;
