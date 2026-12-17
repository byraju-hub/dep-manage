<?php
declare(strict_types=1);

// 세션, CSRF 방어, 역할(권한) 확인.
//
// 로그인은 raju-auth(통합 로그인)가 맡는다. 부서 관리 세션에는 raju-auth 가 준 상태(raju_auth)만 두고, 요청마다 연결 파일로
// "지금도 로그인되어 있고 부서 관리를 써도 되는가"를 확인한다.
//
// 역할: viewer(열람) < teacher(교사) < admin(부서 관리자) < owner(교회 관리자)
// owner 는 raju-auth 의 부서 관리 책임자·최고관리자이고, 나머지는 memberships 에 부서마다 따로 둔다.

const ROLE_RANK = ['viewer' => 1, 'teacher' => 2, 'admin' => 3, 'owner' => 4];

function session_boot(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    // 같은 도메인의 다른 프로그램과 쿠키가 섞이지 않도록 이 사이트 폴더(예: /dm)에만 쿠키를 보낸다.
    $base = rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_name('dm_sid');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => $base === '' ? '/' : $base,
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function csrf_token(): string
{
    session_boot();
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}

function is_unsafe_method(): bool
{
    return !in_array(req_method(), ['GET', 'HEAD', 'OPTIONS'], true);
}

/** 다른 사이트에서 보낸 요청이면 막는다 (Origin 의 주소가 이 사이트와 다를 때). */
function check_origin(): void
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin === '') return;
    $oh = strtolower((string)parse_url($origin, PHP_URL_HOST));
    $hh = strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
    if ($oh !== $hh) json_fail('forbidden_origin', '허용되지 않는 요청입니다.', 403);
}

function verify_csrf(): void
{
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $have = $_SESSION['csrf'] ?? '';
    if ($have === '' || !is_string($sent) || !hash_equals($have, $sent)) {
        json_fail('csrf', '페이지가 오래되었습니다. 새로고침한 뒤 다시 시도해 주세요.', 403);
    }
}

/** 로그인이 안 되었을 때 raju-auth 가 알려 준 이유와 보낼 주소 */
function auth_failure(?array $set = null): ?array
{
    static $f = null;
    if ($set !== null) $f = $set;
    return $f;
}

/** @return array<string, mixed>|null 로그인한 사용자 (raju-auth 계정 + 부서 사용자 줄) */
function current_user(): ?array
{
    static $u = false;
    if ($u !== false) return $u;
    session_boot();
    $state = $_SESSION['raju_auth'] ?? null;
    if (!is_array($state)) return $u = null;
    $r = ra()->check($state, 0, dm_app_home());
    if (!$r['ok']) {
        auth_failure($r);
        if ($r['reason'] === 'login' || $r['reason'] === 'forbidden') unset($_SESSION['raju_auth'], $_SESSION['uid']);
        return $u = null;
    }
    return $u = dm_user_for($r['account']);
}

/**
 * raju-auth 계정의 부서 사용자 줄(dm_users)을 찾고, 없으면 만든다. 로그인할 때와
 * 사용자 목록이 아직 들어온 적 없는 사람을 미리 올릴 때 같이 쓴다. 세션은 건드리지 않는다.
 */
function dm_user_row(array $a): array
{
    $row = row('SELECT * FROM ' . t('users') . ' WHERE account_id = ?', [$a['id']]);
    if (!$row) {
        // 연결 전의 옛 줄: 아이디와 이름이 모두 같을 때만 같은 사람으로 본다.
        $old = $a['is_demo'] ? null : row('SELECT * FROM ' . t('users') . ' WHERE login_id = ? AND name = ? AND account_id IS NULL AND is_demo = 0', [$a['login_id'], $a['name']]);
        if ($old) {
            q('UPDATE ' . t('users') . ' SET account_id = ? WHERE id = ?', [$a['id'], $old['id']]);
        } else {
            $login = val('SELECT 1 FROM ' . t('users') . ' WHERE login_id = ?', [$a['login_id']]) ? 'au' . $a['id'] : $a['login_id'];
            q('INSERT IGNORE INTO ' . t('users') . " (account_id, login_id, password_hash, name, status) VALUES (?, ?, '', ?, 'active')", [$a['id'], $login, $a['name']]);
        }
        $row = row('SELECT * FROM ' . t('users') . ' WHERE account_id = ?', [$a['id']]);
    }
    return $row;
}

/**
 * raju-auth 계정에 맞는 부서 사용자 줄을 찾거나 만들고, 이름·아이디·교회 관리자 표시를 맞춘다.
 * 사용 허가를 받고 처음 들어온 사람은 어느 부서에도 속하지 않는다. 교회 관리자·부서 관리자가 역할을 정한다.
 */
function dm_user_for(array $a): array
{
    $row = dm_user_row($a);
    $login = $row['login_id'];
    if ($a['login_id'] !== $login && !val('SELECT 1 FROM ' . t('users') . ' WHERE login_id = ? AND id <> ?', [$a['login_id'], $row['id']])) $login = $a['login_id'];
    $new = ['name' => $a['name'], 'is_owner' => ($a['is_manager'] || $a['is_demo']) ? 1 : 0, 'is_demo' => $a['is_demo'] ? 1 : 0, 'status' => 'active', 'login_id' => $login];
    foreach ($new as $k => $v) {
        if ((string)$row[$k] !== (string)$v) {
            q('UPDATE ' . t('users') . ' SET name = ?, is_owner = ?, is_demo = ?, status = ?, login_id = ? WHERE id = ?', [...array_values($new), $row['id']]);
            break;
        }
    }
    $_SESSION['uid'] = (int)$row['id']; // 변경 이력이 쓰는 부서 사용자 번호
    return array_merge($row, $new, ['account_id' => $a['id'], 'login_id' => $a['login_id']]);
}

/** 초대 링크로 받은 부서·역할을 적용한다 (통합 로그인에서 들어온 직후). 이미 같거나 더 높은 역할이면 그대로 둔다. */
function dm_apply_invites(array $u): void
{
    foreach (ra()->pendingInvites((int)$u['account_id']) as $p) {
        $dept = (int)($p['payload']['dept'] ?? 0);
        $role = (string)($p['payload']['role'] ?? '');
        if ($dept > 0 && in_array($role, ['admin', 'teacher', 'viewer'], true) && val('SELECT 1 FROM ' . t('departments') . ' WHERE id = ?', [$dept])) {
            $cur = memberships((int)$u['id'])[$dept]['role'] ?? null;
            if (rank($role) > rank($cur)) {
                q('INSERT INTO ' . t('memberships') . ' (user_id, department_id, role) VALUES (?,?,?) ON DUPLICATE KEY UPDATE role = VALUES(role)', [$u['id'], $dept, $role]);
                audit('user.join', 'user', (int)$u['id'], $role);
            }
        }
        ra()->markInviteApplied($p['use_id']);
    }
}

/** 로그인을 요구한다. 변경 요청이면 CSRF 토큰도 확인한다. */
function require_user(): array
{
    check_origin();
    $u = current_user();
    if (!$u) {
        $f = auth_failure();
        json_fail(($f['reason'] ?? '') === 'reauth' ? 'reauth' : 'unauthorized', $f['message'] ?? '로그인이 필요합니다.', 401,
            ['url' => $f['url'] ?? ra()->loginUrl(dm_app_home()), 'reason' => $f['reason'] ?? 'login']);
    }
    if (is_unsafe_method()) verify_csrf();
    return $u;
}

/** @return array<int, array{role: string, teacher_id: ?int}> 부서 id → 역할 */
function memberships(int $userId): array
{
    $out = [];
    foreach (rows('SELECT department_id, role, teacher_id FROM ' . t('memberships') . ' WHERE user_id = ?', [$userId]) as $r) {
        $out[(int)$r['department_id']] = ['role' => $r['role'], 'teacher_id' => $r['teacher_id'] === null ? null : (int)$r['teacher_id']];
    }
    return $out;
}

function rank(?string $role): int
{
    return $role === null ? 0 : (ROLE_RANK[$role] ?? 0);
}

/** 그 부서에서의 역할. 접근 권한이 없으면 null. */
function dept_role(array $user, int $deptId): ?string
{
    if ((int)$user['is_owner'] === 1) return 'owner';
    return memberships((int)$user['id'])[$deptId]['role'] ?? null;
}

/**
 * 부서 화면의 권한 확인. 부서가 없거나 접근 권한이 없으면 404 (부서의 존재를 알려주지 않는다).
 * @return array{user: array, role: string, deptId: int}
 */
function require_dept(int $deptId, string $min = 'viewer'): array
{
    $user = require_user();
    $role = dept_role($user, $deptId);
    $exists = $role !== null && val('SELECT 1 FROM ' . t('departments') . ' WHERE id = ? AND is_active = 1', [$deptId]);
    if (!$exists) json_fail('not_found', '부서를 찾을 수 없습니다.', 404);
    if (rank($role) < rank($min)) json_fail('forbidden', '이 작업을 할 권한이 없습니다.', 403);
    return ['user' => $user, 'role' => $role, 'deptId' => $deptId];
}

function require_owner(): array
{
    $u = require_user();
    if ((int)$u['is_owner'] !== 1) json_fail('forbidden', '교회 관리자만 할 수 있습니다.', 403);
    return $u;
}

function audit(string $action, ?string $type = null, ?int $id = null, ?string $detail = null): void
{
    try {
        $uid = $_SESSION['uid'] ?? null;
        q(
            'INSERT INTO ' . t('audit_log') . ' (user_id, action, target_type, target_id, detail, ip) VALUES (?,?,?,?,?,?)',
            [$uid, $action, $type, $id, $detail === null ? null : mb_substr($detail, 0, 500), client_ip()]
        );
    } catch (Throwable) {
        // 이력 기록이 실패해도 본 작업은 막지 않는다.
    }
}
