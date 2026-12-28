-- Second database for the Pest suite (phpunit.xml uses DB_DATABASE=taallam_laravel_test).
CREATE DATABASE IF NOT EXISTS taallam_laravel_test CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
GRANT ALL PRIVILEGES ON taallam_laravel_test.* TO 'taallam_laravel'@'%';
