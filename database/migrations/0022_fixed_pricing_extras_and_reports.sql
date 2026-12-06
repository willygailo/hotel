-- Migration 0022: Fixed flat-rate room pricing, locked booking rate, and extra person / extra bed charges

UPDATE `rooms` SET `weekend_rate` = NULL;

ALTER TABLE `bookings` ADD COLUMN `extra_persons` INT(5) NOT NULL DEFAULT 0 AFTER `num_guests`;

ALTER TABLE `bookings` ADD COLUMN `extra_beds` INT(5) NOT NULL DEFAULT 0 AFTER `extra_persons`;

ALTER TABLE `bookings` ADD COLUMN `room_rate` DECIMAL(10,2) DEFAULT NULL AFTER `nights`;

ALTER TABLE `bookings` ADD COLUMN `extra_person_fee` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `subtotal`;

ALTER TABLE `bookings` ADD COLUMN `extra_bed_fee` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `extra_person_fee`;

UPDATE `bookings` SET `room_rate` = ROUND(`subtotal` / GREATEST(`nights`, 1), 2) WHERE `room_rate` IS NULL;

INSERT IGNORE INTO `settings` (`key`, `value`, `description`) VALUES
('extra_person_rate', '300', 'Additional fee per extra person or child per night (PHP)'),
('extra_bed_rate', '500', 'Additional fee per extra bed per night (PHP)');
