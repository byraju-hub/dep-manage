<?php
// 부서 관리 × raju-auth 연결 시험. 내 컴퓨터에서만 쓴다.
//   php tests/raju-auth-flow.php
// 필요한 것: raju-auth 저장소(기본 ../raju-auth, RAJU_AUTH_DIR), MariaDB, DB 접속 파일(AU_TEST_DB_CNF, 기본 ../raju-auth/tests/env/db.cnf 의 [client])
// 하는 일:
//   A. 업그레이드: 옛 버전(통합 로그인 전, DM_OLD_REF) 부서 관리를 설치해 사용자·역할을 만들고 백업을 받음 → raju-auth → 새 부서 관리 →
//      같은 비밀번호로 들어가고 역할이 그대로인지, 아이디만 같은 다른 사람은 따로 만드는지, 초대 링크, 옛 백업 복원
//   B. 새로 설치: raju-auth → 부서 관리 → 교회 관리자 입장, 체험 계정
declare(strict_types=1);

$DM = dirname(__DIR__);
$RA = realpath(getenv('RAJU_AUTH_DIR') ?: $DM . '/../raju-auth');
$ENV = __DIR__ . '/env/ra';
$WWW = $ENV . '/www';
$PORT = (int)(getenv('DM_TEST_PORT') ?: 8099);
$BASE = "http://127.0.0.1:$PORT";
$DBNAME = 'dmratest';
const DM_OLD_REF = '5e77839'; // 0.1.2: raju-auth 로 바꾸기 바로 전 커밋

$cnfFile = getenv('AU_TEST_DB_CNF') ?: $RA . '/tests/env/db.cnf';
if (!$RA || !is_file($cnfFile)) exit("raju-auth 저장소나 DB 접속 파일을 찾지 못했습니다. ($cnfFile)\n");
$cnf = parse_ini_file($cnfFile, true, INI_SCANNER_RAW)['client'];
$db = ['host' => $cnf['host'] ?? '127.0.0.1', 'port' => (int)($cnf['port'] ?? 3306), 'user' => $cnf['user'], 'pass' => $cnf['password'] ?? '', 'name' => $DBNAME];

function rrmdir(string $d): void
{
    if (!is_dir($d)) return;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($d);
}
function rcopy(string $from, string $to): void
{
    @mkdir($to, 0777, true);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $f) {
        $dest = $to . substr($f->getPathname(), strlen($from));
        $f->isDir() ? @mkdir($dest, 0777, true) : copy($f->getPathname(), $dest);
    }
}
function fresh_db(): PDO
{
    global $db, $DBNAME;
    $root = new PDO("mysql:host={$db['host']};port={$db['port']};charset=utf8mb4", $db['user'], $db['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $root->exec("DROP DATABASE IF EXISTS `$DBNAME`");
    $root->exec("CREATE DATABASE `$DBNAME` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    return pdo(true);
}
function pdo(bool $new = false): PDO
{
    global $db;
    static $p = null;
    if ($new) $p = null;
    return $p ??= new PDO("mysql:host={$db['host']};port={$db['port']};dbname={$db['name']};charset=utf8mb4", $db['user'], $db['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
}
function one(string $sql): mixed
{
    return pdo()->query($sql)->fetchColumn();
}
/** 서버 파일을 www/<folder> 에 놓는다 (data 폴더는 지키고 나머지는 바꾼다) */
function place(string $folder, string $serverDir): void
{
    global $WWW;
    foreach (['api', 'install', 'migrations'] as $d) {
        rrmdir("$WWW/$folder/$d");
        rcopy("$serverDir/$d", "$WWW/$folder/$d");
    }
    @mkdir("$WWW/$folder/data", 0777, true);
}
function old_server(string $repo, string $name): string
{
    global $ENV;
    $old = "$ENV/old-$name";
    rrmdir($old);
    @mkdir($old, 0777, true);
    exec('git -C ' . escapeshellarg($repo) . ' archive --format=zip -o ' . escapeshellarg("$old/main.zip") . ' ' . DM_OLD_REF . ' server', $o, $rc);
    $zip = new ZipArchive();
    if ($rc === 0 && $zip->open("$old/main.zip") === true) { $zip->extractTo($old); $zip->close(); }
    if (!is_dir("$old/server/api")) exit("옛 버전(" . DM_OLD_REF . ")의 $name 파일을 꺼내지 못했습니다.\n");
    return "$old/server";
}

// ---------- 시험 서버 ----------
rrmdir($WWW);
@mkdir($WWW, 0777, true);
file_put_contents($ENV . '/router.php', <<<'PHP'
<?php
// 시험용 라우터: /auth/* 는 raju-auth, /dm/api/* 는 부서 관리 API (운영의 .htaccess 역할)
$u = rawurldecode((string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$root = __DIR__ . '/www';
if (str_starts_with($u, '/auth/') && !str_starts_with($u, '/auth/install') && !str_starts_with($u, '/auth/assets')) {
    $_SERVER['SCRIPT_NAME'] = '/auth/index.php';
    $_SERVER['SCRIPT_FILENAME'] = $root . '/auth/index.php';
    chdir($root . '/auth');
    require $root . '/auth/index.php';
    return true;
}
if (preg_match('#^/(dm)/api/(?!index\.php)#', $u, $m)) {
    $_SERVER['SCRIPT_NAME'] = '/' . $m[1] . '/api/index.php';
    $_SERVER['SCRIPT_FILENAME'] = $root . $_SERVER['SCRIPT_NAME'];
    chdir(dirname($_SERVER['SCRIPT_FILENAME']));
    require $_SERVER['SCRIPT_FILENAME'];
    return true;
}
return false;
PHP);
$log = $ENV . '/server.log';
$srv = proc_open([PHP_BINARY, '-d', 'opcache.enable_cli=0', '-d', 'opcache.enable=0', '-S', "127.0.0.1:$PORT", '-t', $WWW, $ENV . '/router.php'], [0 => ['pipe', 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $pipes);
register_shutdown_function(fn() => proc_terminate($srv));
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $PORT); $i++) usleep(100000);

// ---------- 도우미 ----------
$pass = 0;
$fail = 0;
function ok(bool $c, string $w, string $x = ''): void
{
    global $pass, $fail;
    if ($c) { $pass++; echo "  ✓ $w\n"; }
    else { $fail++; echo "  ✗ $w" . ($x !== '' ? "\n      " . mb_substr(preg_replace('/\s+/', ' ', strip_tags($x)), 0, 400) : '') . "\n"; }
}
final class Browser
{
    private string $jar;
    /** @var array<string,string> 프로그램별 csrf */
    private array $csrf = [];
    public function __construct() { $this->jar = tempnam(sys_get_temp_dir(), 'dmjar'); }
    public function req(string $method, string $url, mixed $body = null, bool $json = false, string $app = ''): array
    {
        global $BASE;
        $ch = curl_init(str_starts_with($url, 'http') ? $url : $BASE . $url);
        $h = [];
        if ($json) { $h[] = 'Content-Type: application/json'; if (!empty($this->csrf[$app])) $h[] = 'X-CSRF-Token: ' . $this->csrf[$app]; }
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_COOKIEJAR => $this->jar,
            CURLOPT_COOKIEFILE => $this->jar, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $h]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $json ? json_encode($body) : http_build_query($body));
        $res = (string)curl_exec($ch);
        $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        preg_match('/^Location:\s*(.+)$/mi', substr($res, 0, $hs), $m);
        return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'location' => trim($m[1] ?? ''), 'body' => substr($res, $hs)];
    }
    public function get(string $u): array { return $this->req('GET', $u); }
    public function submit(string $page, string $action, array $f): array
    {
        preg_match('/name="csrf" value="([^"]+)"/', $this->get($page)['body'], $m);
        return $this->req('POST', $action, $f + ['csrf' => $m[1] ?? '']);
    }
    public function follow(array $r): array
    {
        for ($i = 0; $i < 10 && $r['location'] !== '' && in_array($r['status'], [301, 302, 303], true); $i++) $r = $this->get($r['location']);
        return $r;
    }
    /** 프로그램 API (JSON). csrf 는 응답에서 받아 둔다. */
    public function api(string $app, string $method, string $path, ?array $body = null): array
    {
        $r = $this->req($method, "/$app/api/v1$path", $body, true, $app);
        $j = json_decode($r['body'], true) ?: [];
        if (isset($j['data']['csrf'])) $this->csrf[$app] = $j['data']['csrf'];
        return ['status' => $r['status'], 'j' => $j, 'raw' => $r['body'], 'd' => $j['data'] ?? null, 'code' => $j['error']['code'] ?? ''];
    }
    /** 화면이 하는 일: /auth/me 가 401 이면 알려 준 주소로 가서 통합 로그인을 거쳐 돌아온다. */
    public function enter(string $app = 'dm'): array
    {
        $me = $this->api($app, 'GET', '/auth/me');
        if ($me['status'] !== 401) return $me;
        $this->follow($this->get((string)($me['j']['error']['url'] ?? '/missing')));
        return $this->api($app, 'GET', '/auth/me');
    }
    /** 백업 파일 올리기 (복원) */
    public function upload(string $path, string $file, array $fields): array
    {
        global $BASE;
        $ch = curl_init($BASE . '/dm/api/v1' . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_TIMEOUT => 120,
            CURLOPT_HTTPHEADER => ['X-CSRF-Token: ' . ($this->csrf['dm'] ?? '')], CURLOPT_POSTFIELDS => $fields + ['backup' => new CURLFile($file, 'application/zip', 'backup.zip')]]);
        $body = (string)curl_exec($ch);
        $j = json_decode($body, true) ?: [];
        return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'j' => $j, 'raw' => $body, 'd' => $j['data'] ?? null];
    }
    public function login(string $id, string $pw): array
    {
        return $this->submit('/auth/login', '/auth/login', ['act' => 'login', 'login_id' => $id, 'password' => $pw]);
    }
}
function install_raju(bool $import): array
{
    global $db, $DBNAME, $WWW;
    $I = new Browser();
    $I->get('/auth/install/'); // 처음 열면 설치 확인 코드 파일이 생긴다
    $I->submit('/auth/install/', '/auth/install/', ['act' => 'check', 'code' => trim((string)@file_get_contents($WWW . '/auth/data/install-code.txt'))]);
    $I->submit('/auth/install/', '/auth/install/', ['act' => 'db', 'host' => $db['host'] . ':' . $db['port'], 'name' => $DBNAME, 'user' => $db['user'], 'pass' => $db['pass'], 'prefix' => 'au_']);
    return $I->submit('/auth/install/', '/auth/install/', $import
        ? ['act' => 'install', 'mode' => 'import', 'site' => '시험교회']
        : ['act' => 'install', 'mode' => 'new', 'site' => '시험교회', 'aname' => '관리자', 'login' => 'admin', 'pw' => 'admin-pass-1', 'pw2' => 'admin-pass-1']);
}
function db_fields(string $host): array
{
    global $db, $DBNAME;
    return ['host' => $host, 'name' => $DBNAME, 'user' => $db['user'], 'pass' => $db['pass']];
}
/** 부서 설치 화면 1~3단계. 옛 버전은 접속 주소의 포트를 DSN 모양으로 적어야 한다. */
function install_dm_head(Browser $I, bool $old = false): void
{
    global $db;
    $I->submit('/dm/install/', '/dm/install/', ['act' => 'check']);
    $I->submit('/dm/install/', '/dm/install/', ['act' => 'db', 'prefix' => 'dm_'] + db_fields($db['host'] . ($old ? ';port=' : ':') . $db['port']));
    $I->submit('/dm/install/', '/dm/install/', ['act' => 'org', 'church' => '시험교회', 'preset' => 'youth', 'dept' => '중고등부', 'sample' => '1']);
}

// ================= A. 업그레이드 =================
echo "\nA. 업그레이드 (지금 버전 부서 관리 → raju-auth → 새 부서 관리)\n";
fresh_db();
rcopy($RA . '/server', "$WWW/auth");
place('dm', old_server($DM, 'dm'));
$I = new Browser();
install_dm_head($I, true);
$r = $I->submit('/dm/install/', '/dm/install/', ['act' => 'install', 'login' => 'admin', 'aname' => '관리자', 'pw' => 'admin-pass-1', 'pw2' => 'admin-pass-1']);
ok(str_contains($r['body'], '설치가 끝났어요'), '지금 버전 부서 관리 설치', $r['body']);
$d1 = (int)one('SELECT id FROM dm_departments ORDER BY id LIMIT 1');
$d2 = (int)one('SELECT id FROM dm_departments ORDER BY id DESC LIMIT 1');
$st = pdo()->prepare('INSERT INTO dm_users (login_id, password_hash, name, status) VALUES (?, ?, ?, ?)');
foreach ([['teacher1', '박교사', 'active'], ['same', '김같음', 'active'], ['clash', '이부서', 'active'], ['waiting', '최대기', 'pending'], ['stopped', '정지됨', 'disabled']] as [$l, $n, $s]) {
    $st->execute([$l, password_hash("$l-pass-1", PASSWORD_DEFAULT), $n, $s]);
    $uid = (int)pdo()->lastInsertId();
    if ($l === 'teacher1') pdo()->exec("INSERT INTO dm_memberships (user_id, department_id, role) VALUES ($uid, $d1, 'teacher')");
    if ($l === 'clash') pdo()->exec("INSERT INTO dm_memberships (user_id, department_id, role) VALUES ($uid, $d1, 'viewer')");
}
// 지금 버전의 백업을 받아 둔다 (나중에 새 버전에서 복원)
$O = new Browser();
$O->api('dm', 'GET', '/church');
$r = $O->api('dm', 'POST', '/auth/login', ['loginId' => 'admin', 'password' => 'admin-pass-1']);
ok(($r['d']['user']['isOwner'] ?? false) === true, '지금 버전에서 교회 관리자 로그인', $r['raw']);
$oldZip = $ENV . '/old-backup.zip';
$z = $O->req('GET', '/dm/api/v1/system/backup');
file_put_contents($oldZip, $z['body']);
ok(str_starts_with($z['body'], 'PK'), '지금 버전 백업 내려받기', substr($z['body'], 0, 200));

ok(str_contains(install_raju(false)['body'], '설치가 끝났습니다'), 'raju-auth 설치 (최고관리자 admin)');
$ins = pdo()->prepare("INSERT INTO au_accounts (login_id, password_hash, name) VALUES (?, ?, ?)");
$ins->execute(['same', password_hash('same-auth-pass', PASSWORD_DEFAULT), '김같음']);
$ins->execute(['clash', password_hash('other-pass-1', PASSWORD_DEFAULT), '다른사람']);

place('dm', $DM . '/server');
$r = (new Browser())->api('dm', 'GET', '/auth/me');
ok($r['status'] === 503 && $r['code'] === 'update_pending', '새 파일만 올리면 /install/ 을 열라고 안내', $r['raw']);
$r = (new Browser())->get('/dm/install/');
ok(str_contains($r['body'], '데이터베이스를 새 버전으로 바꿨어요') && !str_contains($r['body'], 'class="err"'), '새 부서 관리 적용', $r['body']);
ok(str_contains($r['body'], 'clash') && str_contains($r['body'], 'clash.dm'), '아이디만 같은 다른 사람은 새 아이디로 만들고 알려 줌', $r['body']);
ok((int)one('SELECT COUNT(*) FROM dm_users WHERE account_id IS NULL') === 0, '부서 사용자 모두 통합 로그인 계정과 이어짐');
$acc = fn(string $l) => (int)one("SELECT account_id FROM dm_users WHERE login_id = '$l'");
ok($acc('same') === (int)one("SELECT id FROM au_accounts WHERE login_id = 'same'") && (int)one("SELECT COUNT(*) FROM au_accounts WHERE name = '김같음'") === 1, '아이디·이름이 같으면 같은 사람');
ok($acc('clash') !== (int)one("SELECT id FROM au_accounts WHERE login_id = 'clash'"), '이름이 다르면 남의 계정에 잇지 않음');
ok($acc('admin') === (int)one("SELECT id FROM au_accounts WHERE login_id = 'admin'"), '교회 관리자 = 최고관리자');
$g = pdo()->query("SELECT u.login_id, g.status, g.is_manager FROM au_grants g JOIN dm_users u ON u.account_id = g.account_id WHERE g.app_code = 'dm'")->fetchAll(PDO::FETCH_UNIQUE);
ok(($g['admin']['is_manager'] ?? 0) == 1 && ($g['teacher1']['status'] ?? '') === 'active' && ($g['waiting']['status'] ?? '') === 'requested' && ($g['stopped']['status'] ?? '') === 'suspended', '가입 승인·대기·정지·교회 관리자가 사용 허가로 옮겨짐', json_encode($g));

$T = new Browser();
$T->login('teacher1', 'teacher1-pass-1');
$r = $T->enter();
ok(($r['d']['user']['roleLabel'] ?? '') === '부서 교사' && ($r['d']['memberships'][0]['deptId'] ?? 0) === $d1, '기존 비밀번호 → 부서 역할 그대로', $r['raw']);
ok($T->api('dm', 'GET', '/departments')['status'] === 200 && $T->api('dm', 'GET', '/users')['status'] === 403, '교사는 자기 부서만, 사용자 관리 불가');
$C = new Browser();
$C->login('clash.dm', 'clash-pass-1');
ok(($C->enter()['d']['user']['roleLabel'] ?? '') === '열람', '새 아이디(clash.dm)와 옛 비밀번호로 들어옴');
foreach (['waiting' => '신청 대기', 'stopped' => '정지'] as $l => $why) {
    $B = new Browser();
    $B->login($l, "$l-pass-1");
    $r = $B->get('/auth/login?app=dm&return=/dm/');
    ok(!str_contains($r['location'], '/dm/'), "$why 였던 사람은 통합 로그인에서 막힘", $r['body']);
}

$A = new Browser();
$A->login('admin', 'admin-pass-1');
$r = $A->enter();
ok(($r['d']['user']['isOwner'] ?? false) === true, '교회 관리자로 들어옴', $r['raw']);
$users = array_column($A->api('dm', 'GET', '/users')['d'] ?? [], null, 'loginId');
ok(($users['stopped']['status'] ?? '') === 'disabled' && ($users['teacher1']['status'] ?? '') === 'active' && ($users['same']['status'] ?? '') === 'pending', '사용자 목록: 정지·사용·부서 배정 대기', json_encode($users, JSON_UNESCAPED_UNICODE));
$tid = $users['teacher1']['id'];
ok($A->api('dm', 'PATCH', "/users/$tid", ['memberships' => [['deptId' => $d1, 'role' => 'admin']]])['status'] === 200, '교회 관리자가 부서 관리자 지정');

// ---------- 초대 링크 ----------
$r = $T->api('dm', 'POST', '/invites', ['deptId' => $d1, 'role' => 'teacher', 'maxUses' => 1, 'days' => 7]);
ok($r['status'] === 200 && str_starts_with($r['d']['url'] ?? '', '/auth/invite?t='), '부서 관리자가 자기 부서 교사 초대 링크를 만듦', $r['raw']);
$link = (string)($r['d']['url'] ?? '');
ok($T->api('dm', 'POST', '/invites', ['deptId' => $d1, 'role' => 'admin'])['status'] === 403, '부서 관리자는 부서 관리자 초대 불가');
ok($T->api('dm', 'POST', '/invites', ['deptId' => $d2, 'role' => 'teacher'])['status'] === 403, '남의 부서 초대 불가');
$r2 = $A->api('dm', 'POST', '/invites', ['deptId' => $d2, 'role' => 'viewer']);
ok($r2['status'] === 200, '교회 관리자는 어느 부서든', $r2['raw']);
ok(array_column($T->api('dm', 'GET', '/invites')['d'] ?? [], 'deptId') === [$d1], '부서 관리자에게는 자기 부서 초대만 보임');
ok($T->api('dm', 'DELETE', '/invites/' . $r2['d']['id'])['status'] === 404 && $A->api('dm', 'DELETE', '/invites/' . $r2['d']['id'])['status'] === 200, '남의 부서 초대는 못 거둠');
$N = new Browser();
$res = $N->follow($N->submit($link, $link, ['act' => 'signup', 'agree' => '1', 'login_id' => 'newteacher', 'name' => '새교사', 'password' => 'newteacher-pass', 'password2' => 'newteacher-pass']));
$r = $N->api('dm', 'GET', '/auth/me');
ok(($r['d']['user']['roleLabel'] ?? '') === '부서 교사' && ($r['d']['memberships'][0]['deptId'] ?? 0) === $d1, '초대 링크로 가입 → 부서·역할이 바로 적용', $r['raw'] . $res['body']);
$users = array_column($T->api('dm', 'GET', '/users')['d'] ?? [], null, 'loginId');
ok(isset($users['newteacher']) && isset($users['same']) && !isset($users['admin']), '부서 관리자 목록: 자기 부서 사람과 배정 대기자', implode(',', array_keys($users)));
ok($T->api('dm', 'PATCH', '/users/' . $users['same']['id'], ['memberships' => [['deptId' => $d1, 'role' => 'viewer']]])['status'] === 200, '부서 관리자가 배정 대기자에게 역할');
ok($T->api('dm', 'PATCH', '/users/' . $users['newteacher']['id'], ['memberships' => [['deptId' => $d1, 'role' => 'admin']]])['status'] === 403, '부서 관리자는 관리자 역할을 줄 수 없음');

// ---------- 즉시 반영 ----------
$nid = (int)one("SELECT id FROM au_accounts WHERE login_id = 'newteacher'");
$A->submit("/auth/admin/account?id=$nid", "/auth/admin/account?id=$nid", ['act' => 'grant_suspend', 'app' => 'dm']);
ok($N->api('dm', 'GET', '/departments')['status'] === 401, '사용 정지 → 바로 끝남');
$taid = (int)one("SELECT id FROM au_accounts WHERE login_id = 'teacher1'");
pdo()->exec("UPDATE au_sessions SET l2_active_at = NOW() - INTERVAL 31 MINUTE WHERE account_id = $taid");
$r = $T->api('dm', 'GET', '/departments');
ok($r['status'] === 401 && $r['code'] === 'reauth' && str_contains($r['j']['error']['url'] ?? '', 'app=dm'), '30분 쓰지 않으면 비밀번호 재확인', $r['raw']);
$r = $C->api('dm', 'POST', '/auth/logout', []);
ok(($r['d']['url'] ?? '') === '/auth/logout?app=dm', '로그아웃은 통합 로그인 로그아웃 주소를 돌려줌', $r['raw']);

// ---------- 옛 백업 복원 ----------
$A->api('dm', 'GET', '/auth/me');
$r = $A->upload('/system/restore', $oldZip, ['confirm' => '복원']);
ok($r['status'] === 200, '지금 버전에서 받은 백업을 새 버전에서 복원', $r['raw']);
ok((int)one('SELECT COUNT(*) FROM dm_users WHERE account_id IS NULL') === 0 && (int)one("SELECT COUNT(*) FROM dm_users WHERE login_id = 'admin' AND account_id IS NOT NULL") === 1, '복원 뒤 구조를 맞추고 계정과 다시 이음');
$A2 = new Browser();
$A2->login('admin', 'admin-pass-1');
ok(($A2->enter()['d']['user']['isOwner'] ?? false) === true && $A2->api('dm', 'GET', '/departments')['status'] === 200, '복원 뒤에도 들어와 씀');

// ================= B. 새로 설치 =================
echo "\nB. 새로 설치 (raju-auth → 부서 관리)\n";
$errA = @file_get_contents("$WWW/dm/data/app.log") ?: '';
ok($errA === '', '업그레이드 쪽 서버 오류 기록 없음', $errA);
fresh_db();
foreach (['auth', 'dm'] as $d) rrmdir("$WWW/$d");
rcopy($RA . '/server', "$WWW/auth");
place('dm', $DM . '/server');
ok(str_contains(install_raju(false)['body'], '설치가 끝났습니다'), 'raju-auth 설치');
$I = new Browser();
install_dm_head($I);
$r = $I->submit('/dm/install/', '/dm/install/', ['act' => 'install', 'au_prefix' => 'zz_', 'auth_url' => '/auth']);
ok(str_contains(html_entity_decode($r['body'], ENT_QUOTES), "표 앞글자 'zz_')를 찾지 못했어요"), '틀린 앞글자면 설치하지 않고 안내', $r['body']);
ok((int)one("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'dm\\_%'") === 0, '그때는 부서 표가 남지 않음');
$r = $I->submit('/dm/install/', '/dm/install/', ['act' => 'install', 'au_prefix' => 'au_', 'auth_url' => '/auth']);
ok(str_contains($r['body'], '설치가 끝났어요'), '부서 관리 설치 (통합 로그인 연결)', $r['body']);
$A = new Browser();
$A->login('admin', 'admin-pass-1');
$r = $A->enter();
ok(($r['d']['user']['isOwner'] ?? false) === true && $A->api('dm', 'GET', '/departments')['status'] === 200, '최고관리자는 교회 관리자로 바로 들어옴', $r['raw']);
ok($A->api('dm', 'GET', '/church')['status'] === 200, '교회 정보');

$A->submit('/auth/admin/settings', '/auth/admin/settings', ['act' => 'demo_on']);
$D = new Browser();
$D->login('demo', '1234');
$r = $D->enter();
ok(($r['d']['user']['isDemo'] ?? false) === true && $D->api('dm', 'GET', '/departments')['status'] === 200, '체험 계정은 보기', $r['raw']);
$dep = (int)one('SELECT id FROM dm_departments ORDER BY id LIMIT 1');
ok($D->api('dm', 'POST', '/invites', ['deptId' => $dep, 'role' => 'viewer'])['status'] === 403 && $D->api('dm', 'GET', '/users')['status'] === 403, '체험 계정은 쓰기·사용자 목록 불가');

foreach (['auth', 'dm'] as $d) {
    $err = @file_get_contents("$WWW/$d/data/app.log") ?: '';
    ok($err === '', "$d 서버 오류 기록 없음", $err);
}

echo "\n통과 $pass · 실패 $fail\n";
exit($fail ? 1 : 0);
