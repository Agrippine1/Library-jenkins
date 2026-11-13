CREATE DATABASE IF NOT EXISTS library_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE library_db;
CREATE TABLE IF NOT EXISTS books (
 id INT AUTO_INCREMENT PRIMARY KEY,
 title VARCHAR(200) NOT NULL,
 author VARCHAR(150) NOT NULL,
 isbn VARCHAR(40) UNIQUE,
 category VARCHAR(100),
 status ENUM('Available','Borrowed') NOT NULL DEFAULT 'Available',
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE IF NOT EXISTS members (
 id INT AUTO_INCREMENT PRIMARY KEY,
 full_name VARCHAR(150) NOT NULL,
 email VARCHAR(150) NOT NULL UNIQUE,
 phone VARCHAR(30),
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE IF NOT EXISTS loans (
 id INT AUTO_INCREMENT PRIMARY KEY,
 book_id INT NOT NULL,
 member_id INT NOT NULL,
 borrowed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 returned_at TIMESTAMP NULL,
 FOREIGN KEY (book_id) REFERENCES books(id),
 FOREIGN KEY (member_id) REFERENCES members(id)
);
INSERT IGNORE INTO books (id,title,author,isbn,category,status) VALUES
(1,'Things Fall Apart','Chinua Achebe','9780385474542','Novel','Available'),
(2,'Introduction to Algorithms','Thomas H. Cormen','9780262046305','Technology','Available'),
(3,'The River Between','Ngugi wa Thiong’o','978043590','Literature','Available');
INSERT IGNORE INTO members (id,full_name,email,phone) VALUES
(1,'Demo Student','student@example.com','0780000000');
