<?php
declare(strict_types=1);

// Apache/cPanel alternative to the Node endpoint. No PHP framework required.
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function respond(int $status, array $body): never {
    http_response_code($status);
    echo json_encode($body);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    respond(405, ['error' => 'Send a POST request.']);
}
if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json'
    || ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') {
    respond(403, ['error' => 'Use the enquiry form on this website.']);
}

$raw = file_get_contents('php://input', false, null, 0, 6001);
if ($raw === false || strlen($raw) > 6000) {
    respond(413, ['error' => 'Please shorten your message.']);
}
$fields = json_decode($raw, true);
if (!is_array($fields)) {
    respond(400, ['error' => 'Please check your form and try again.']);
}
$choices = json_decode(<<<'OPTIONS'
{"course":["Class 9 Foundation","Class 10 Foundation","11th & 12th Science","NEET","JEE","MHT-CET","NDA","NATA","11th & 12th Commerce","CA Foundation","UPSC","MPSC","IBPS","SSC","Scholarship test","General enquiry"],"campus":["Sangli","Tasgaon","Either campus"],"level":["Class 8 or below","Class 9","Class 10","Class 11","Class 12","After Class 12","Graduate / Other"]}
OPTIONS, true, 8, JSON_THROW_ON_ERROR);

$row = [];
foreach (['student','phone','email','level','campus','course','message'] as $key) {
    $row[$key] = is_string($fields[$key] ?? null) ? trim($fields[$key]) : '';
}
foreach ($choices as $key => $allowed) {
    if (!in_array($row[$key], $allowed, true)) {
        respond(400, ['error' => 'Check your class, campus and course.']);
    }
}
if (!preg_match('/^.{2,80}$/usD', $row['student']) || !preg_match('/^[6-9][0-9]{9}$/D', $row['phone'])
    || !preg_match('/^.{0,800}$/usD', $row['message']) || strlen($row['email']) > 160
    || ($row['email'] !== '' && !filter_var($row['email'], FILTER_VALIDATE_EMAIL))
    || ($fields['consent'] ?? '') !== 'yes') {
    respond(400, ['error' => 'Check your details, including the mobile number and email address.']);
}

// On cPanel this directory sits next to public_html. Never save submissions in it.
umask(0077);
$folder = dirname(__DIR__, 2) . '/.deccan-private';
$failure = ['error' => 'Unable to save your enquiry. Please try again later.'];
if (!is_dir($folder) && !mkdir($folder, 0700, true) && !is_dir($folder)) {
    respond(500, $failure);
}

// A single small counter file covers one minute, with no plain IP addresses.
$counter = fopen($folder . '/limits.json', 'c+');
if (!$counter || !flock($counter, LOCK_EX)) {
    respond(500, $failure);
}
$counts = json_decode(stream_get_contents($counter), true);
$minute = intdiv(time(), 60);
if (($counts['minute'] ?? 0) !== $minute) {
    $counts = ['minute' => $minute];
}
$key = hash('sha256', $minute . ':' . ($_SERVER['REMOTE_ADDR'] ?? ''));
if (($counts[$key] ?? 0) >= 12) {
    fclose($counter);
    respond(429, ['error' => 'Please wait one minute before trying again.']);
}
$counts[$key] = ($counts[$key] ?? 0) + 1;
rewind($counter);
ftruncate($counter, 0);
fwrite($counter, json_encode($counts));
fclose($counter);

$row['id'] = strtoupper(bin2hex(random_bytes(4)));
$row['createdAt'] = gmdate('Y-m-d\TH:i:s\Z');
$row['consent'] = true;
$line = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
if (file_put_contents($folder . '/enquiries.jsonl', $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
    respond(500, $failure);
}
respond(201, ['id' => $row['id']]);
