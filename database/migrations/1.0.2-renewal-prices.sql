-- A special price agreed with one customer, kept for every renewal. Empty means the plan's own price.
ALTER TABLE `service_orders` ADD COLUMN `renewal_price` decimal(10,2) DEFAULT NULL AFTER `next_due_date`;
ALTER TABLE `service_order_addons` ADD COLUMN `renewal_price` decimal(10,2) DEFAULT NULL AFTER `billing_mode`;
