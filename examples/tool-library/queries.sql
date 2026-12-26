-- What the running release does. {tools.id} becomes the id of an existing tool.

-- name: tools on the start page
SELECT id, label, status FROM tools WHERE status = 'free' ORDER BY label LIMIT 20;

-- name: one member
SELECT * FROM members WHERE id = {members.id};

-- name: new member
INSERT INTO members (name, email, phone, joined) VALUES ('Mia', 'mia@example.org', NULL, NOW());

-- name: report a tool as lost
UPDATE tools SET status = 'lost' WHERE id = {tools.id};

-- name: lend a tool
INSERT INTO loans (tool_id, member_id, lent_at) VALUES ({tools.id}, {members.id}, NOW());
