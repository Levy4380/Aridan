-- Separate database for the Pest test suite.
CREATE DATABASE IF NOT EXISTS aridan_testing;
GRANT ALL PRIVILEGES ON aridan_testing.* TO 'aridan'@'%';
