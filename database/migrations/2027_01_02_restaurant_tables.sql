-- Adds table management for existing Restora installations.
CREATE TABLE restaurant_tables (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 restaurant_id BIGINT UNSIGNED NOT NULL,
 table_name VARCHAR(40) NOT NULL,
 capacity TINYINT UNSIGNED NOT NULL DEFAULT 2,
 is_active TINYINT(1) NOT NULL DEFAULT 1,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_restaurant_table_name (restaurant_id,table_name),
 UNIQUE KEY uq_restaurant_table_tenant_id (restaurant_id,id),
 KEY idx_restaurant_tables_active (restaurant_id,is_active,table_name),
 CONSTRAINT fk_restaurant_tables_restaurant FOREIGN KEY (restaurant_id) REFERENCES restaurants(id) ON DELETE CASCADE,
 CONSTRAINT chk_restaurant_table_capacity CHECK (capacity BETWEEN 1 AND 40)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
