-- Run after checking and merging any duplicate category names within each restaurant.
ALTER TABLE menu_categories ADD UNIQUE KEY uq_category_tenant_name (restaurant_id,name);
