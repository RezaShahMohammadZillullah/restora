-- Apply after schema.sql. Composite foreign keys prevent cross-tenant references.
ALTER TABLE users ADD UNIQUE KEY uq_users_tenant_id (restaurant_id,id);
ALTER TABLE menu_categories ADD UNIQUE KEY uq_categories_tenant_id (restaurant_id,id);
ALTER TABLE menu_items ADD UNIQUE KEY uq_menu_tenant_id (restaurant_id,id);
ALTER TABLE orders ADD UNIQUE KEY uq_orders_tenant_id (restaurant_id,id);

ALTER TABLE menu_items
  DROP FOREIGN KEY fk_menu_category,
  ADD CONSTRAINT fk_menu_category_tenant
    FOREIGN KEY (restaurant_id,category_id)
    REFERENCES menu_categories (restaurant_id,id)
    ON DELETE RESTRICT;

ALTER TABLE orders
  DROP FOREIGN KEY fk_orders_user,
  ADD CONSTRAINT fk_orders_user_tenant
    FOREIGN KEY (restaurant_id,created_by)
    REFERENCES users (restaurant_id,id)
    ON DELETE RESTRICT;

ALTER TABLE order_items
  DROP FOREIGN KEY fk_items_order,
  DROP FOREIGN KEY fk_items_menu,
  ADD CONSTRAINT fk_items_order_tenant
    FOREIGN KEY (restaurant_id,order_id)
    REFERENCES orders (restaurant_id,id)
    ON DELETE CASCADE,
  ADD CONSTRAINT fk_items_menu_tenant
    FOREIGN KEY (restaurant_id,menu_item_id)
    REFERENCES menu_items (restaurant_id,id)
    ON DELETE RESTRICT;

ALTER TABLE payments
  DROP FOREIGN KEY fk_payments_order,
  DROP FOREIGN KEY fk_payments_user,
  ADD CONSTRAINT fk_payments_order_tenant
    FOREIGN KEY (restaurant_id,order_id)
    REFERENCES orders (restaurant_id,id)
    ON DELETE CASCADE,
  ADD CONSTRAINT fk_payments_user_tenant
    FOREIGN KEY (restaurant_id,received_by)
    REFERENCES users (restaurant_id,id)
    ON DELETE RESTRICT;

-- Note: the application must still scope every SELECT/UPDATE/DELETE by restaurant_id.
-- Database constraints are defense-in-depth, not a replacement for authorization.

ALTER TABLE inventory_items ADD UNIQUE KEY uq_inventory_tenant_id (restaurant_id,id);

ALTER TABLE stock_movements
  DROP FOREIGN KEY fk_stock_item,
  DROP FOREIGN KEY fk_stock_user,
  ADD CONSTRAINT fk_stock_item_tenant
    FOREIGN KEY (restaurant_id,inventory_item_id)
    REFERENCES inventory_items (restaurant_id,id)
    ON DELETE CASCADE,
  ADD CONSTRAINT fk_stock_user_tenant
    FOREIGN KEY (restaurant_id,created_by)
    REFERENCES users (restaurant_id,id)
    ON DELETE RESTRICT;
