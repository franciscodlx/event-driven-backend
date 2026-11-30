-- Demo catalogue. SKU-LIMITED has a single unit to make stock-out scenarios easy to reproduce.
INSERT INTO products (sku, name, available) VALUES
  ('SKU-001', 'Paracetamol 500mg x 20', 1000),
  ('SKU-002', 'Ibuprofeno 400mg x 10', 1000),
  ('SKU-003', 'Omeprazol 20mg x 14', 500),
  ('SKU-004', 'Loratadina 10mg x 10', 500),
  ('SKU-LIMITED', 'Edición limitada', 1)
ON CONFLICT (sku) DO NOTHING;
