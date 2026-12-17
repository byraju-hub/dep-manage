<?php
declare(strict_types=1);

// raju-auth(통합 로그인) 연결. 계정·비밀번호·사용 허가는 raju-auth 가 맡고, 부서 관리는 부서별 역할과 교사 연결만 정한다.
// 교회 관리자(is_owner) = raju-auth 의 부서 관리 책임자(최고관리자는 모든 프로그램의 책임자).
// dm_ra_* 함수는 PDO 와 앞글자만 받는다. 설치 화면과 마이그레이션(설정 파일이 아직 없을 때)에서도 쓴다.

require_once __DIR__ . '/raju-auth-client.php';

/** 이 프로그램이 따르는 연결 규칙의 최소 버전 (4: 부서 관리자가 초대) */
const DM_RA_MIN_CONTRACT = 4;
const DM_RA_APP = 'dm';

/** raju-auth 표 앞글자와 주소. 설치 화면이 settings 에 적어 둔다. 없으면 au_ · /auth */
function dm_ra_settings(PDO $pdo, string $p): array
{
    $c = [];
    try {
        $st = $pdo->prepare("SELECT v FROM `{$p}settings` WHERE k = 'raju_auth'");
        $st->execute();
        $c = json_decode((string)$st->fetchColumn(), true) ?: [];
    } catch (Throwable) {
    }
    // 처음 설치할 때는 settings 에 적기 전에 마이그레이션이 돌므로 설치 화면이 정한 값을 쓴다.
    if (!$c && isset($GLOBALS['dm_ra_install'])) $c = $GLOBALS['dm_ra_install'];
    $prefix = (string)($c['prefix'] ?? 'au_');
    $url = (string)($c['url'] ?? '/auth');
    if (!preg_match('/^[a-z][a-z0-9]{0,14}_$/', $prefix)) $prefix = 'au_';
    if (!RajuAuthClient::isSafePath($url)) $url = '/auth';
    return ['prefix' => $prefix, 'url' => rtrim($url, '/')];
}

function dm_ra_set(PDO $pdo, string $p, string $key, mixed $value): void
{
    $pdo->prepare("INSERT INTO `{$p}settings` (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")
        ->execute([$key, json_encode($value, JSON_UNESCAPED_UNICODE)]);
}

function dm_ra_save_settings(PDO $pdo, string $p, string $prefix, string $url): void
{
    dm_ra_set($pdo, $p, 'raju_auth', ['prefix' => $prefix, 'url' => rtrim($url, '/')]);
}

/** raju-auth 가 같은 DB 에 맞는 버전으로 있는지. 문제가 있으면 안내 글, 없으면 빈 글. */
function dm_ra_problem(PDO $pdo, string $auPrefix): string
{
    $d = RajuAuthClient::detect($pdo, $auPrefix);
    if (!$d['installed']) return "이 데이터베이스에서 raju-auth(통합 로그인, 표 앞글자 '{$auPrefix}')를 찾지 못했어요. 부서 관리는 raju-auth 가 먼저 설치되어 있어야 해요.";
    if ($d['contract'] < DM_RA_MIN_CONTRACT) return "raju-auth 의 연결 규칙 버전이 {$d['contract']} 이에요. 부서 관리는 " . DM_RA_MIN_CONTRACT . ' 이상이 필요하니 raju-auth 를 새 버전으로 올리고 /install/ 을 한 번 열어 주세요.';
    return '';
}

/**
 * 부서 사용자(dm_users)를 raju-auth 계정과 잇는다. 부서 계정은 교적 계정과 따로 만든 것이라, 아이디만 같으면
 * 다른 사람일 수 있다. 그래서 **아이디와 이름이 모두 같을 때**(또는 교회 관리자와 raju-auth 최고관리자)만 같은 사람으로 본다.
 * raju-auth 에 없으면 비밀번호 해시째 만들고, 아이디는 같은데 이름이 다르면 아이디 뒤에 .dm 을 붙여 따로 만든다.
 * 몇 번 불러도 결과가 같다. @return list<array{name: string, old: string, new: string}> 아이디를 바꿔 만든 사람
 */
function dm_ra_link_accounts(PDO $pdo, string $dm, string $au): array
{
    $one = function (string $sql, array $params) use ($pdo): ?array {
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        $st->closeCursor();
        return $r ?: null;
    };
    $link = $pdo->prepare("UPDATE `{$dm}users` SET account_id = ? WHERE id = ?");
    $verify = $pdo->prepare("UPDATE `{$au}accounts` SET member_status = 'verified', member_verified_at = NOW() WHERE id = ? AND member_status <> 'verified'");
    $create = $pdo->prepare("INSERT INTO `{$au}accounts` (login_id, password_hash, name, phone, email, status, member_status, member_requested_at, member_verified_at, must_change_password, imported_from, created_at, last_login_at)
        VALUES (?, ?, ?, ?, ?, 'active', ?, ?, ?, ?, 'dm', ?, ?)");
    $renamed = [];
    foreach ($pdo->query("SELECT * FROM `{$dm}users` WHERE account_id IS NULL AND is_demo = 0 ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $u) {
        $a = $one("SELECT id, name, is_super FROM `{$au}accounts` WHERE login_id = ? AND is_demo = 0", [$u['login_id']]);
        if ($a) {
            $same = trim((string)$a['name']) === trim((string)$u['name']) || ((int)$u['is_owner'] === 1 && (int)$a['is_super'] === 1);
            if ($same && !$one("SELECT id FROM `{$dm}users` WHERE account_id = ?", [$a['id']])) {
                $link->execute([$a['id'], $u['id']]);
                if ($u['status'] === 'active') $verify->execute([$a['id']]);
                continue;
            }
        }
        if ((string)$u['password_hash'] === '') continue;
        $login = (string)$u['login_id'];
        for ($i = 1; $one("SELECT id FROM `{$au}accounts` WHERE login_id = ?", [$login]); $i++) {
            $login = mb_substr((string)$u['login_id'], 0, 44) . '.dm' . ($i > 1 ? $i : '');
        }
        $pending = $u['status'] === 'pending';
        $create->execute([$login, $u['password_hash'], $u['name'], (string)($u['phone'] ?? ''), (string)($u['email'] ?? ''),
            $pending ? 'requested' : 'verified', $pending ? $u['created_at'] : null, $pending ? null : $u['created_at'],
            (int)$u['must_change_password'], $u['created_at'], $u['last_login_at']]);
        $link->execute([(int)$pdo->lastInsertId(), $u['id']]);
        if ($login !== $u['login_id']) $renamed[] = ['name' => (string)$u['name'], 'old' => (string)$u['login_id'], 'new' => $login];
    }
    return $renamed;
}

/**
 * 부서의 가입 승인·정지·교회 관리자를 raju-auth 의 부서 관리 사용 허가로 옮긴다 (처음 한 번).
 * 사용 → 허가, 승인 대기 → 신청, 사용 중지 → 정지. 교회 관리자는 부서 관리 책임자가 된다.
 */
function dm_ra_copy_grants(PDO $pdo, string $dm, string $au): int
{
    return $pdo->exec("INSERT IGNORE INTO `{$au}grants` (account_id, app_code, status, is_manager, requested_at, decided_at)
        SELECT u.account_id, '" . DM_RA_APP . "',
               CASE u.status WHEN 'active' THEN 'active' WHEN 'disabled' THEN 'suspended' ELSE 'requested' END,
               IF(u.status = 'active' AND u.is_owner = 1, 1, 0), u.created_at, IF(u.status = 'pending', NULL, u.created_at)
          FROM `{$dm}users` u WHERE u.account_id IS NOT NULL AND u.is_demo = 0");
}

/** 부서 관리를 raju-auth 프로그램 목록에 등록한다. $base 는 부서 관리 폴더 주소(예: /dm) */
function dm_ra_register(PDO $pdo, string $au, string $base): void
{
    RajuAuthClient::register($pdo, $au, [
        'code' => DM_RA_APP,
        'name' => '부서 관리',
        'base_path' => $base . '/',
        'callback_path' => $base . '/api/v1/auth/callback',
        'required_level' => 2,
        'signup_mode' => 'approval',
        'sort_order' => 40,
        'version' => defined('DM_VERSION') ? DM_VERSION : '',
    ]);
}

// ===== API 안에서 쓰는 것 (설정 파일이 있을 때) =====

function ra_settings(): array
{
    static $s = null;
    return $s ??= dm_ra_settings(db(), (string)dm_config()['prefix']);
}

function ra(): RajuAuthClient
{
    static $c = null;
    return $c ??= new RajuAuthClient(db(), ['app' => DM_RA_APP, 'prefix' => ra_settings()['prefix'], 'auth_url' => ra_settings()['url']]);
}

/**
 * raju-auth 에서 부서 관리 사용 허가를 받았지만 부서 사용자 줄(dm_users)이 아직 없는 계정들.
 * 한 번도 들어오지 않았어도 사용자 목록에 올려 부서를 정할 수 있게 한다. 체험·정지 계정은 뺀다.
 * @return list<array<string, mixed>> ra()->account() 의 요약
 */
function dm_ra_unlisted(): array
{
    $au = ra_settings()['prefix'];
    $ids = db()->query("SELECT a.id FROM `{$au}accounts` a WHERE a.status = 'active' AND COALESCE(a.is_demo, 0) = 0
        AND NOT EXISTS (SELECT 1 FROM " . t('users') . ' u WHERE u.account_id = a.id) ORDER BY a.id')->fetchAll(PDO::FETCH_COLUMN);
    $out = [];
    foreach ($ids as $id) {
        $a = ra()->account((int)$id);
        if ($a && $a['can_use'] && !$a['is_demo']) $out[] = $a;
    }
    return $out;
}

/** 부서 관리 화면의 첫 주소 (예: /dm/) */
function dm_app_home(): string
{
    $p = str_replace(chr(92), '/', dirname(dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/api/index.php'))));
    return rtrim($p, '/') . '/';
}
