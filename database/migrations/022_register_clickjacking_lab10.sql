-- Register Lab 10: Basic clickjacking with CSRF token protection.
USE breachlab;

UPDATE labs
SET category = 'Clickjacking',
    title = 'Basic Clickjacking with CSRF Token Protection',
    description = 'Assess how framing can affect a sensitive account action in this training shop.',
    difficulty = 'Easy',
    points = 100,
    is_enabled = 1,
    expected_flag_hash = 'b46d94e67d9acc97cc09ce6411eb2ef2515602fc1f08bb9ee9858b9aa07ac506',
    expected_flag_hash_algorithm = 'sha256'
WHERE id = 10;
