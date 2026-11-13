<?php
header('Content-Type: application/json; charset=utf-8');
require __DIR__ . '/src/db.php';
$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$input = json_decode(file_get_contents('php://input'), true) ?? [];
function respond($data, int $code=200): never { http_response_code($code); echo json_encode($data); exit; }
try {
  $pdo = db();
  if ($path === '/api/health') respond(['status'=>'ok','message'=>'Library API is running']);
  if ($path === '/api/books' && $method === 'GET') {
    $q = trim($_GET['q'] ?? '');
    $stmt = $pdo->prepare('SELECT * FROM books WHERE title LIKE ? OR author LIKE ? OR isbn LIKE ? ORDER BY id DESC');
    $like = "%$q%"; $stmt->execute([$like,$like,$like]); respond($stmt->fetchAll());
  }
  if ($path === '/api/books' && $method === 'POST') {
    foreach (['title','author'] as $field) if (empty(trim($input[$field] ?? ''))) respond(['error'=>"$field is required"],422);
    $stmt=$pdo->prepare('INSERT INTO books(title,author,isbn,category) VALUES(?,?,?,?)');
    $stmt->execute([trim($input['title']),trim($input['author']),$input['isbn'] ?: null,$input['category'] ?: null]);
    respond(['message'=>'Book added successfully','id'=>$pdo->lastInsertId()],201);
  }
  if (preg_match('#^/api/books/(\d+)$#',$path,$m)) {
    $id=(int)$m[1];
    if ($method==='PUT') {
      $stmt=$pdo->prepare('UPDATE books SET title=?,author=?,isbn=?,category=? WHERE id=?');
      $stmt->execute([trim($input['title']??''),trim($input['author']??''),$input['isbn']??null,$input['category']??null,$id]);
      respond(['message'=>'Book updated']);
    }
    if ($method==='DELETE') {
      $check=$pdo->prepare("SELECT COUNT(*) FROM loans WHERE book_id=? AND returned_at IS NULL"); $check->execute([$id]);
      if ($check->fetchColumn()) respond(['error'=>'Return this book before deleting it'],409);
      $stmt=$pdo->prepare('DELETE FROM books WHERE id=?'); $stmt->execute([$id]); respond(['message'=>'Book deleted']);
    }
  }
  if ($path==='/api/members' && $method==='GET') respond($pdo->query('SELECT * FROM members ORDER BY full_name')->fetchAll());
  if ($path==='/api/members' && $method==='POST') {
    if (empty(trim($input['full_name']??'')) || !filter_var($input['email']??'',FILTER_VALIDATE_EMAIL)) respond(['error'=>'Enter a member name and valid email'],422);
    $stmt=$pdo->prepare('INSERT INTO members(full_name,email,phone) VALUES(?,?,?)'); $stmt->execute([trim($input['full_name']),trim($input['email']),$input['phone']??null]);
    respond(['message'=>'Member registered','id'=>$pdo->lastInsertId()],201);
  }
  if ($path==='/api/loans' && $method==='GET') {
    $sql='SELECT l.id,l.borrowed_at,l.returned_at,b.title AS book_title,m.full_name AS member_name FROM loans l JOIN books b ON b.id=l.book_id JOIN members m ON m.id=l.member_id ORDER BY l.id DESC';
    respond($pdo->query($sql)->fetchAll());
  }
  if ($path==='/api/loans' && $method==='POST') {
    $pdo->beginTransaction();
    $stmt=$pdo->prepare("UPDATE books SET status='Borrowed' WHERE id=? AND status='Available'"); $stmt->execute([(int)($input['book_id']??0)]);
    if (!$stmt->rowCount()) { $pdo->rollBack(); respond(['error'=>'Book is not available'],409); }
    $stmt=$pdo->prepare('INSERT INTO loans(book_id,member_id) VALUES(?,?)'); $stmt->execute([(int)$input['book_id'],(int)$input['member_id']]);
    $pdo->commit(); respond(['message'=>'Book borrowed successfully'],201);
  }
  if (preg_match('#^/api/loans/(\d+)/return$#',$path,$m) && $method==='POST') {
    $pdo->beginTransaction();
    $stmt=$pdo->prepare('SELECT book_id FROM loans WHERE id=? AND returned_at IS NULL FOR UPDATE'); $stmt->execute([(int)$m[1]]); $loan=$stmt->fetch();
    if (!$loan) { $pdo->rollBack(); respond(['error'=>'Active loan not found'],404); }
    $pdo->prepare('UPDATE loans SET returned_at=NOW() WHERE id=?')->execute([(int)$m[1]]);
    $pdo->prepare("UPDATE books SET status='Available' WHERE id=?")->execute([$loan['book_id']]);
    $pdo->commit(); respond(['message'=>'Book returned successfully']);
  }
  if ($path==='/api/stats' && $method==='GET') {
    respond(['books'=>(int)$pdo->query('SELECT COUNT(*) FROM books')->fetchColumn(),'available'=>(int)$pdo->query("SELECT COUNT(*) FROM books WHERE status='Available'")->fetchColumn(),'borrowed'=>(int)$pdo->query("SELECT COUNT(*) FROM books WHERE status='Borrowed'")->fetchColumn(),'members'=>(int)$pdo->query('SELECT COUNT(*) FROM members')->fetchColumn()]);
  }
  respond(['error'=>'Endpoint not found'],404);
} catch (PDOException $e) { respond(['error'=>'Database operation failed','detail'=>$e->getCode()==='23000'?'The ISBN or email may already exist.':'Check that the database is ready and the submitted data is valid.'],500); }
catch (Throwable $e) { respond(['error'=>'Server error'],500); }
