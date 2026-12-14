-- A request and its order are committed together, to make retries safe.
CREATE TABLE order_creation_requests (
    user_id INTEGER NOT NULL,
    request_key TEXT NOT NULL,
    payload_hash TEXT NOT NULL,
    order_id INTEGER,
    created_at TEXT NOT NULL,
    PRIMARY KEY (user_id, request_key),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE SET NULL
);
CREATE INDEX idx_order_creation_request_order ON order_creation_requests(order_id);
