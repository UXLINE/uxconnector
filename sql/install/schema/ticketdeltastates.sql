CREATE TABLE `glpi_plugin_uxconnector_ticketdeltastates` (
    `table_name` varchar(80) CHARACTER SET ascii NOT NULL,
    `source_id` int unsigned NOT NULL,
    `target_id` int unsigned NOT NULL,
    `row_hash` char(64) CHARACTER SET ascii NOT NULL,
    PRIMARY KEY (`table_name`, `source_id`),
    UNIQUE KEY `local_row` (`table_name`, `target_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;
