<?php
declare(strict_types=1);

// 내 정보, raju-auth 입장권 받기, 로그아웃. 로그인·가입·비밀번호는 raju-auth(통합 로그인)가 맡는다.

const ROLE_LABELS = ['owner' => '교회 관리자', 'admin' => '부서 관리자', 'teacher' => '부서 교사', 'viewer' => '열람'];

function me_payload(array $u): array
{
    $mem = memberships((int)$u['id']);
    $best = (int)$u['is_owner'] === 1 ? 'owner' : null;
    $list = [];
    foreach ($mem as $deptId => $m) {
        $list[] = ['deptId' => $deptId, 'role' => $m['role']];
        if ($best !== 'owner' && rank($m['role']) > rank($best)) $best = $m['role'];
    }
    return [
        'user' => [
            'id' => (int)$u['id'],
            'accountId' => (int)$u['account_id'],
            'name' => $u['name'],
            'loginId' => $u['login_id'],
            'isOwner' => (int)$u['is_owner'] === 1,
            'isDemo' => (int)($u['is_demo'] ?? 0) === 1,
            'roleLabel' => $best === null ? '역할 없음' : ROLE_LABELS[$best],
        ],
        'memberships' => $list,
        'csrf' => csrf_token(),
        'authHome' => ra()->homeUrl(),
        'passwordUrl' => ra()->passwordUrl(dm_app_home()),
        'logoutUrl' => ra()->logoutUrl(),
    ];
}

route('GET', '/auth/me', function () {
    return me_payload(require_user());
});

// raju-auth 가 보낸 1회용 입장권을 받는 주소 (raju-auth 에 callback_path 로 등록되어 있다).
route('GET', '/auth/callback', function () {
    session_boot();
    $r = ra()->redeem((string)($_GET['t'] ?? ''));
    if (!$r['ok']) {
        header('Location: ' . $r['url'], true, 303);
        exit;
    }
    session_regenerate_id(true); // 세션 고정 공격 방지
    $_SESSION = ['raju_auth' => $r['state']];
    $u = dm_user_for($r['account']);
    if ((int)$u['is_demo'] !== 1) {
        q('UPDATE ' . t('users') . ' SET last_login_at = NOW() WHERE id = ?', [$u['id']]);
        dm_apply_invites($u);
    }
    audit('login');
    header('Cache-Control: no-store');
    header('Location: ' . ra()->safeReturn((string)($_GET['r'] ?? '')), true, 303);
    exit;
});

// 부서 관리 세션을 지우고, 모든 프로그램에서 로그아웃하도록 raju-auth 로그아웃 주소를 돌려준다.
route('POST', '/auth/logout', function () {
    check_origin();
    session_boot();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $c = session_get_cookie_params();
        setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $c['path'], 'secure' => $c['secure'], 'httponly' => true, 'samesite' => 'Lax']);
    }
    session_destroy();
    return ['url' => ra()->logoutUrl()];
});
