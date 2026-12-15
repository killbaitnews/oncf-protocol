CREATE TABLE IF NOT EXISTS oncf_state (id INTEGER PRIMARY KEY, document CLOB NOT NULL);
MERGE INTO oncf_state (id, document) KEY(id) SELECT 1, '{}' WHERE NOT EXISTS (SELECT 1 FROM oncf_state WHERE id = 1);
