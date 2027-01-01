# QR menu and ordering

Each restaurant's primary mapped domain serves `/menu.html`. Customers can browse available items and submit an order. The API resolves the restaurant from the exact request host; it never accepts a tenant ID from the browser. Prices are reloaded from the database, and public orders are limited by session-based request throttling. Orders enter the shared POS/Kitchen queue with order type `qr`.

For production, place the restaurant's `/menu.html` URL in its printed QR code. Customer order tracking uses a random 256-bit display key; only its SHA-256 hash is stored. The customer display key expires 24 hours after order creation.

This first release uses polling and browser-based display. Payment gateway, menu administration, image upload controls, and hardware QR print workflow are not included yet.
