<?php
declare(strict_types=1);

// 부서, 사용자(부서 역할), 초대 링크. 계정·사용 허가·정지·비밀번호는 raju-auth(통합 로그인)가 맡는다.

const GRADE_TONES = ['중1' => 'blue', '중2' => 'green', '중3' => 'orange', '고1' => 'pink', '고2' => 'violet', '고3' => 'teal', '졸업' => 'slate'];

// ===== 부서 =====

/** 사용자가 볼 수 있는 부서 id 목록 (owner 는 전부) */
function accessible_dept_ids(array $u): array
{
    if ((int)$u['is_owner'] === 1) {
        return array_map('intval', array_column(rows('SELECT id FROM ' . t('departments') . ' WHERE is_active = 1 ORDER BY sort, id'), 'id'));
    }
    return array_map('intval', array_column(rows(
        'SELECT d.id FROM ' . t('departments') . ' d JOIN ' . t('memberships') . ' m ON m.department_id = d.id WHERE m.user_id = ? AND d.is_active = 1 ORDER BY d.sort, d.id',
        [$u['id']]
    ), 'id'));
}

route('GET', '/departments', function () {
    $u = require_user();
    $ids = accessible_dept_ids($u);
    if (!$ids) return [];
    $out = [];
    foreach (rows('SELECT * FROM ' . t('departments') . ' WHERE id IN (' . marks($ids) . ') ORDER BY sort, id', $ids) as $d) {
        $out[] = dept_row_to_json($d, grade_levels_of((int)$d['id']));
    }
    return $out;
});

/** 학년 단계 이름 목록으로 grade_levels 를 만든다. 순서대로 next_id 를 이어 준다. */
function create_grade_levels(int $deptId, array $labels): void
{
    $cycle = 0;
    $prev = null;
    $ids = [];
    foreach (array_values($labels) as $i => $label) {
        $label = trim((string)$label);
        if ($label === '' || mb_strlen($label) > 30) continue;
        $isGrad = $label === '졸업';
        $tone = GRADE_TONES[$label] ?? ($isGrad ? 'slate' : (str_starts_with($label, '예비') ? null : TONES[$cycle++ % 8]));
        $id = insert_id(
            'INSERT INTO ' . t('grade_levels') . ' (department_id, label, tone, sort, is_graduate) VALUES (?,?,?,?,?)',
            [$deptId, $label, $tone, $i, $isGrad ? 1 : 0]
        );
        if ($prev !== null) q('UPDATE ' . t('grade_levels') . ' SET next_id = ? WHERE id = ?', [$id, $prev]);
        $prev = $id;
        $ids[] = $id;
    }
}

route('POST', '/departments', function () {
    require_owner();
    $b = body();
    $name = in_str($b, 'name', 50, true, '부서 이름');
    $terms = clean_terms(is_array($b['terms'] ?? null) ? $b['terms'] : []);
    $terms['department'] = $name;
    $grades = is_array($b['grades'] ?? null) ? $b['grades'] : [];
    $sort = (int)val('SELECT COALESCE(MAX(sort), 0) + 1 FROM ' . t('departments'));
    $id = insert_id(
        'INSERT INTO ' . t('departments') . ' (name, pastor_name, head_name, terms, sort) VALUES (?,?,?,?,?)',
        [$name, in_str($b, 'pastorName', 50), in_str($b, 'headName', 50), json_encode($terms, JSON_UNESCAPED_UNICODE), $sort]
    );
    create_grade_levels($id, $grades);
    seed_custom_defaults($id);
    audit('department.create', 'department', $id, $name);
    return dept_row_to_json(row('SELECT * FROM ' . t('departments') . ' WHERE id = ?', [$id]), grade_levels_of($id));
});

route('PUT', '/d/{dept}', function (array $p) {
    $ctx = require_dept((int)$p['dept'], 'admin');
    $b = body();
    $name = in_str($b, 'name', 50, true, '부서 이름');
    $d = row('SELECT terms FROM ' . t('departments') . ' WHERE id = ?', [$ctx['deptId']]);
    $terms = clean_terms(json_decode((string)$d['terms'], true) ?: []);
    $terms['department'] = $name;
    q(
        'UPDATE ' . t('departments') . ' SET name = ?, pastor_name = ?, head_name = ?, terms = ? WHERE id = ?',
        [$name, in_str($b, 'pastorName', 50), in_str($b, 'headName', 50), json_encode($terms, JSON_UNESCAPED_UNICODE), $ctx['deptId']]
    );
    audit('department.update', 'department', $ctx['deptId']);
    return null;
});

route('PUT', '/d/{dept}/terms', function (array $p) {
    $ctx = require_dept((int)$p['dept'], 'admin');
    $terms = clean_terms(is_array(body()['terms'] ?? null) ? body()['terms'] : []);
    q('UPDATE ' . t('departments') . ' SET name = ?, terms = ? WHERE id = ?', [$terms['department'], json_encode($terms, JSON_UNESCAPED_UNICODE), $ctx['deptId']]);
    audit('department.terms', 'department', $ctx['deptId']);
    return null;
});

// ===== 학년 단계 =====

/** sort 순서대로 next_id 를 다시 이어 준다. (마지막 단계의 next_id 는 비운다.) */
function relink_grades(int $deptId): void
{
    $ids = array_map('intval', array_column(rows('SELECT id FROM ' . t('grade_levels') . ' WHERE department_id = ? ORDER BY sort, id', [$deptId]), 'id'));
    foreach ($ids as $i => $id) {
        q('UPDATE ' . t('grade_levels') . ' SET next_id = ?, sort = ? WHERE id = ?', [$ids[$i + 1] ?? null, $i, $id]);
    }
}

route('POST', '/d/{dept}/grade-levels', function (array $p) {
    $ctx = require_dept((int)$p['dept'], 'admin');
    $b = body();
    $label = in_str($b, 'label', 30, true, '이름');
    $tone = in_enum($b, 'tone', TONES, 'blue', '색');
    // 졸업 단계가 있으면 그 앞에 끼워 넣는다.
    $gradSort = val('SELECT MIN(sort) FROM ' . t('grade_levels') . ' WHERE department_id = ? AND is_graduate = 1', [$ctx['deptId']]);
    $sort = $gradSort !== null ? (int)$gradSort : (int)val('SELECT COALESCE(MAX(sort), -1) + 1 FROM ' . t('grade_levels') . ' WHERE department_id = ?', [$ctx['deptId']]);
    if ($gradSort !== null) q('UPDATE ' . t('grade_levels') . ' SET sort = sort + 1 WHERE department_id = ? AND sort >= ?', [$ctx['deptId'], $sort]);
    $id = insert_id('INSERT INTO ' . t('grade_levels') . ' (department_id, label, tone, sort) VALUES (?,?,?,?)', [$ctx['deptId'], $label, $tone, $sort]);
    relink_grades($ctx['deptId']);
    audit('grade.create', 'grade', $id);
    return ['id' => $id];
});

function load_grade(int $id): array
{
    $g = row('SELECT * FROM ' . t('grade_levels') . ' WHERE id = ?', [$id]);
    if (!$g) json_fail('not_found', '학년 단계를 찾을 수 없습니다.', 404);
    require_dept((int)$g['department_id'], 'admin');
    return $g;
}

route('PUT', '/grade-levels/{id}', function (array $p) {
    $g = load_grade((int)$p['id']);
    $b = body();
    q('UPDATE ' . t('grade_levels') . ' SET label = ?, tone = ? WHERE id = ?', [in_str($b, 'label', 30, true, '이름'), in_enum($b, 'tone', TONES, (string)($g['tone'] ?? 'blue'), '색'), $g['id']]);
    audit('grade.update', 'grade', (int)$g['id']);
    return null;
});

route('DELETE', '/grade-levels/{id}', function (array $p) {
    $g = load_grade((int)$p['id']);
    if (val('SELECT 1 FROM ' . t('students') . ' WHERE grade_level_id = ? LIMIT 1', [$g['id']])) {
        json_fail('in_use', '이 단계에 속한 학생이 있어서 지울 수 없어요. 학생을 먼저 다른 단계로 옮겨 주세요.', 409);
    }
    q('DELETE FROM ' . t('grade_levels') . ' WHERE id = ?', [$g['id']]);
    relink_grades((int)$g['department_id']);
    audit('grade.delete', 'grade', (int)$g['id']);
    return null;
});

// ===== 사용자 =====

/** 이 사용자(caller)가 관리할 수 있는 부서 id 목록. owner 는 전부 (null = 제한 없음). */
function managed_dept_ids(array $caller): ?array
{
    if ((int)$caller['is_owner'] === 1) return null;
    return array_map('intval', array_column(rows('SELECT department_id FROM ' . t('memberships') . " WHERE user_id = ? AND role = 'admin'", [$caller['id']]), 'department_id'));
}

function require_user_admin(): array
{
    $u = require_user();
    $managed = managed_dept_ids($u);
    if ($managed !== null && !$managed) json_fail('forbidden', '사용자를 관리할 권한이 없습니다.', 403);
    return $u;
}

/** 대상 사용자를 caller 가 관리할 수 있는지 (owner 이거나, 대상이 caller 가 관리하는 부서에 속해 있을 때) */
function can_manage_user(array $caller, array $target): bool
{
    if ((int)$target['is_owner'] === 1) return false; // owner 는 다른 사람이 바꿀 수 없다
    $managed = managed_dept_ids($caller);
    if ($managed === null) return true;
    $theirs = array_keys(memberships((int)$target['id']));
    // 아직 어느 부서에도 속하지 않은 사람(통합 로그인에서 허가를 받고 처음 들어온 사람)은 모든 부서 관리자가 볼 수 있다.
    if (!$theirs) return true;
    return (bool)array_intersect($managed, $theirs);
}

route('GET', '/users', function () {
    $caller = require_user_admin();
    $managed = managed_dept_ids($caller);
    // 부서 관리 사용 허가를 받았지만 아직 한 번도 들어오지 않은 사람도 줄을 만들어 '부서 배정 대기'로 올린다.
    foreach (dm_ra_unlisted() as $a) dm_user_row($a);
    // 통합 로그인에서 온 사람만 (연결 전의 옛 줄·체험 계정은 빼고)
    $users = rows('SELECT * FROM ' . t('users') . ' WHERE account_id IS NOT NULL AND is_demo = 0 ORDER BY id');
    $depts = array_column(rows('SELECT id, name FROM ' . t('departments')), 'name', 'id');
    $out = [];
    foreach ($users as $u) {
        $acc = ra()->account((int)$u['account_id']);
        if (!$acc) continue;
        $owner = $acc['is_manager'];
        $mem = memberships((int)$u['id']);
        $status = !$acc['can_use'] ? 'disabled' : (!$owner && !$mem ? 'pending' : 'active'); // pending: 부서 배정 대기
        // 부서 관리자는 자기 부서 사람, 부서 배정 대기자, 자기 자신만 본다.
        if ($managed !== null && (int)$u['id'] !== (int)$caller['id'] && !array_intersect($managed, array_keys($mem)) && !(!$mem && $status === 'pending')) continue;
        $out[] = [
            'id' => (int)$u['id'], 'accountId' => (int)$u['account_id'], 'loginId' => $acc['login_id'], 'name' => $acc['name'], 'isOwner' => $owner,
            'status' => $status, 'lastLoginAt' => $u['last_login_at'], 'createdAt' => $u['created_at'],
            'memberships' => array_map(fn($id, $m) => ['deptId' => $id, 'deptName' => $depts[$id] ?? '', 'role' => $m['role']], array_keys($mem), $mem),
        ];
    }
    usort($out, fn($a, $b) => [$a['status'] !== 'pending', $a['id']] <=> [$b['status'] !== 'pending', $b['id']]);
    return $out;
});

// 부서별 역할만 바꾼다. 이름·정지·비밀번호는 통합 로그인에서.
route('PATCH', '/users/{id}', function (array $p) {
    $caller = require_user_admin();
    $target = row('SELECT * FROM ' . t('users') . ' WHERE id = ? AND account_id IS NOT NULL AND is_demo = 0', [(int)$p['id']]);
    if (!$target || !can_manage_user($caller, $target)) json_fail('not_found', '사용자를 찾을 수 없습니다.', 404);
    if ((int)$target['id'] === (int)$caller['id']) json_fail('forbidden', '내 계정은 여기서 바꿀 수 없습니다.', 403);
    $b = body();
    $managed = managed_dept_ids($caller);

    if (isset($b['memberships']) && is_array($b['memberships'])) {
        foreach ($b['memberships'] as $m) {
            $deptId = (int)($m['deptId'] ?? 0);
            $role = $m['role'] ?? null;
            if ($managed !== null && !in_array($deptId, $managed, true)) continue; // 내가 관리하지 않는 부서는 건드리지 못한다
            if (!val('SELECT 1 FROM ' . t('departments') . ' WHERE id = ?', [$deptId])) continue;
            if ($role === null) {
                q('DELETE FROM ' . t('memberships') . ' WHERE user_id = ? AND department_id = ?', [$target['id'], $deptId]);
            } elseif (in_array($role, ['admin', 'teacher', 'viewer'], true)) {
                // 부서 관리자는 교회 관리자만 정한다. (이미 부서 관리자인 값을 그대로 보내는 것은 둔다)
                if ($role === 'admin' && $managed !== null && (memberships((int)$target['id'])[$deptId]['role'] ?? '') !== 'admin') json_fail('forbidden', '부서 관리자 역할은 교회 관리자만 줄 수 있습니다.', 403);
                q('INSERT INTO ' . t('memberships') . ' (user_id, department_id, role) VALUES (?,?,?) ON DUPLICATE KEY UPDATE role = VALUES(role)', [$target['id'], $deptId, $role]);
            }
        }
        audit('user.roles', 'user', (int)$target['id']);
    }
    return null;
});

// ===== 초대 링크 (통합 로그인) =====
// 링크로 가입하거나 수락하면 교인 확인과 부서 관리 사용 허가가 함께 되고, 처음 들어올 때 정한 부서·역할이 적용된다.
// 부서 관리자는 자기 부서의 교사·열람만, 교회 관리자는 모두 초대할 수 있다.

/** 이 사람이 볼 수 있는 초대만 */
function visible_invites(array $caller): array
{
    $managed = managed_dept_ids($caller);
    return array_values(array_filter(ra()->invites(), fn($i) => $managed === null || in_array((int)($i['payload']['dept'] ?? 0), $managed, true)));
}

route('GET', '/invites', function () {
    $caller = require_user_admin();
    $depts = array_column(rows('SELECT id, name FROM ' . t('departments')), 'name', 'id');
    return array_map(function (array $i) use ($depts) {
        $dept = (int)($i['payload']['dept'] ?? 0);
        return ['id' => $i['id'], 'deptId' => $dept ?: null, 'deptName' => $depts[$dept] ?? null, 'role' => (string)($i['payload']['role'] ?? ''),
            'expiresAt' => $i['expires_at'], 'maxUses' => $i['max_uses'], 'usedCount' => $i['used_count']];
    }, visible_invites($caller));
});

route('POST', '/invites', function () {
    $caller = require_user_admin();
    $b = body();
    $deptId = in_int($b, 'deptId');
    $managed = managed_dept_ids($caller);
    $name = $deptId === null ? null : val('SELECT name FROM ' . t('departments') . ' WHERE id = ?', [$deptId]);
    if ($name === null) json_fail('invalid', '부서를 선택해 주세요.', 422);
    if ($managed !== null && !in_array($deptId, $managed, true)) json_fail('forbidden', '이 부서의 초대 링크를 만들 권한이 없습니다.', 403);
    $role = in_enum($b, 'role', ['admin', 'teacher', 'viewer'], 'teacher', '역할');
    if ($role === 'admin' && $managed !== null) json_fail('forbidden', '부서 관리자 초대는 교회 관리자만 만들 수 있습니다.', 403);
    $maxUses = max(1, min(100, in_int($b, 'maxUses', 1) ?? 1));
    $days = max(1, min(90, in_int($b, 'days', 7) ?? 7));
    // 권한은 위에서 확인했으므로 부서 관리자(책임자 아님)도 만들 수 있게 맡긴다.
    $inv = ra()->createInvite((int)$caller['account_id'], ['dept' => $deptId, 'role' => $role], $days, $maxUses, $name . ' ' . ROLE_LABELS[$role], $managed !== null);
    audit('invite.create', 'invite', $inv['id']);
    return $inv; // url 은 지금 한 번만 알 수 있다
});

route('DELETE', '/invites/{id}', function (array $p) {
    $caller = require_user_admin();
    $id = (int)$p['id'];
    if (!in_array($id, array_column(visible_invites($caller), 'id'), true)) json_fail('not_found', '초대 링크를 찾을 수 없습니다.', 404);
    ra()->revokeInvite($id);
    audit('invite.delete', 'invite', $id);
    return null;
});

// ===== 부서 보관 · 순서 · 삭제 (교회 관리자) =====

/** 보관한 부서까지 모두 (설정 → 부서 관리 화면용) */
route('GET', '/departments/all', function () {
    require_owner();
    $out = [];
    foreach (rows('SELECT * FROM ' . t('departments') . ' ORDER BY is_active DESC, sort, id') as $d) {
        $j = dept_row_to_json($d, grade_levels_of((int)$d['id']));
        $j['archived'] = (int)$d['is_active'] !== 1;
        $j['students'] = (int)val('SELECT COUNT(*) FROM ' . t('students') . ' WHERE department_id = ?', [$d['id']]);
        $j['teachers'] = (int)val('SELECT COUNT(*) FROM ' . t('teachers') . ' WHERE department_id = ?', [$d['id']]);
        $out[] = $j;
    }
    return $out;
});

// 보관하면 목록과 전환 메뉴에서 사라지고(자료는 그대로), 다시 꺼낼 수 있다. 마지막 남은 부서는 보관할 수 없다.
route('POST', '/departments/{id}/archive', function (array $p) {
    require_owner();
    $d = row('SELECT id, is_active FROM ' . t('departments') . ' WHERE id = ?', [(int)$p['id']]);
    if (!$d) json_fail('not_found', '부서를 찾을 수 없습니다.', 404);
    $archive = !empty(body()['archived']);
    if ($archive && (int)val('SELECT COUNT(*) FROM ' . t('departments') . ' WHERE is_active = 1 AND id <> ?', [$d['id']]) === 0) {
        json_fail('last_dept', '마지막 남은 부서는 보관할 수 없어요.', 422);
    }
    q('UPDATE ' . t('departments') . ' SET is_active = ? WHERE id = ?', [$archive ? 0 : 1, $d['id']]);
    audit($archive ? 'department.archive' : 'department.restore', 'department', (int)$d['id']);
    return null;
});

// 부서 순서. 받은 id 순서대로 번호를 다시 매긴다.
route('PUT', '/departments/order', function () {
    require_owner();
    $ids = array_values(array_filter(array_map('intval', is_array(body()['ids'] ?? null) ? body()['ids'] : []), fn($i) => $i > 0));
    foreach ($ids as $i => $id) q('UPDATE ' . t('departments') . ' SET sort = ? WHERE id = ?', [$i + 1, $id]);
    audit('department.order');
    return null;
});

// 부서와 그 부서의 모든 자료를 지운다. 보관한 부서만, 이름을 똑같이 입력해야 지워진다.
route('DELETE', '/departments/{id}', function (array $p) {
    require_owner();
    $d = row('SELECT * FROM ' . t('departments') . ' WHERE id = ?', [(int)$p['id']]);
    if (!$d) json_fail('not_found', '부서를 찾을 수 없습니다.', 404);
    if ((int)$d['is_active'] === 1) json_fail('not_archived', '먼저 부서를 보관한 뒤에 지울 수 있어요.', 422);
    if (in_str(body(), 'confirmName', 50) !== $d['name']) json_fail('confirm', '확인을 위해 부서 이름을 똑같이 입력해 주세요.', 422);
    // 사진 파일은 DB 가 지워지면 찾을 수 없으니 먼저 지운다.
    foreach (['students', 'teachers'] as $tbl) {
        foreach (rows('SELECT photo_path FROM ' . t($tbl) . ' WHERE department_id = ? AND photo_path IS NOT NULL', [$d['id']]) as $r) delete_photo($r['photo_path']);
    }
    foreach (['students' => 'student', 'teachers' => 'teacher'] as $tbl => $type) {
        foreach (rows('SELECT id FROM ' . t($tbl) . ' WHERE department_id = ?', [$d['id']]) as $r) cm_unlink($type, (int)$r['id']);
    }
    q('DELETE FROM ' . t('memberships') . ' WHERE department_id = ?', [$d['id']]);
    foreach (ra()->invites() as $i) if ((int)($i['payload']['dept'] ?? 0) === (int)$d['id']) ra()->revokeInvite($i['id']);
    q('DELETE FROM ' . t('invites') . ' WHERE department_id = ?', [$d['id']]); // 옛 초대 코드
    q('DELETE FROM ' . t('departments') . ' WHERE id = ?', [$d['id']]);
    audit('department.delete', 'department', (int)$d['id'], $d['name']);
    return null;
});
