<?php
declare(strict_types=1);

// 설치 마법사. 브라우저에서 /install/ 에 들어와 DB 정보, 교회·부서, 통합 로그인(raju-auth) 연결만 입력하면 설치가 끝난다.
// 계정은 raju-auth 가 맡으므로 관리자 계정을 만들지 않는다. 교회 관리자는 raju-auth 의 부서 관리 책임자(최고관리자 포함)다.
// 설치가 끝나면 data/config.php 가 생기고, 그 뒤로 이 화면은 "이미 설치됨"만 보여준다.

define('DM_ROOT', dirname(__DIR__));
define('DM_DATA', DM_ROOT . '/data');
require DM_ROOT . '/api/lib/util.php';
require DM_ROOT . '/api/lib/migrate.php';
require DM_ROOT . '/api/lib/sample.php';
require DM_ROOT . '/api/lib/rajuauth.php';
require __DIR__ . '/finalize.php';

ini_set('display_errors', '0');
date_default_timezone_set('Asia/Seoul');
mb_internal_encoding('UTF-8');

$base = rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/install/index.php')), '/'); // 예: /dm
session_name('dm_install');
session_set_cookie_params(['lifetime' => 0, 'path' => ($base === '' ? '' : $base) . '/install/', 'httponly' => true, 'samesite' => 'Lax']);
session_start();

function h(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

// 부서 종류별 기본 용어와 학년 단계 (화면의 presets.ts 와 같은 내용)
function presets(): array
{
    $t = DEFAULT_TERMS;
    return [
        'youth' => ['중고등부', '중1 ~ 고3', $t, ['예비 중1', '중1', '중2', '중3', '고1', '고2', '고3', '졸업']],
        'infant' => ['영아부', '0 ~ 3세', array_merge($t, ['department' => '영아부', 'student' => '아기', 'teacher' => '선생님', 'grade' => '나이', 'head' => '부서장']), ['0세', '1세', '2세', '3세']],
        'kinder' => ['유치부', '4 ~ 7세', array_merge($t, ['department' => '유치부', 'student' => '어린이', 'teacher' => '선생님', 'head' => '부서장']), ['4세', '5세', '6세', '7세']],
        'elementary' => ['유초등부', '초1 ~ 초6', array_merge($t, ['department' => '유초등부', 'student' => '어린이', 'teacher' => '선생님', 'head' => '부서장']), ['초1', '초2', '초3', '초4', '초5', '초6']],
        'teens' => ['청소년부', '용어가 다른 중고등부', array_merge($t, ['department' => '청소년부', 'student' => '청소년', 'teacher' => '선생님', 'class' => '소그룹', 'grade' => '기수', 'head' => '부서장', 'pastor' => '담당목사', 'visit' => '만남', 'newMember' => '새친구']), ['1기', '2기', '3기', '4기', '5기', '6기']],
        'young' => ['청년부', '대학 · 청년', array_merge($t, ['department' => '청년부', 'student' => '청년', 'teacher' => '리더', 'class' => '목장', 'grade' => '구분', 'head' => '회장', 'visit' => '돌봄', 'newMember' => '새친구']), ['대학 새내기', '대학생', '사회초년생']],
        'custom' => ['직접 설정', '설치 뒤에 만들기', $t, []],
    ];
}

function page(string $title, string $content, int $step = 0): never
{
    $steps = ['환경 점검', '데이터베이스', '교회 · 부서', '통합 로그인', '완료'];
    echo '<!doctype html><html lang="ko"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>' . h($title) . ' · dep-manage 설치</title><style>
:root{--accent:#2563eb;--ink:#17202a;--muted:#5b6678;--line:#e1e7f5;--line2:#d5ddf0;--bg:#f3f6ff}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:14px/1.6 "Noto Sans KR","Malgun Gothic","Apple SD Gothic Neo",system-ui,sans-serif}
.wrap{max-width:760px;margin:0 auto;padding:32px 16px 64px}.brand{display:flex;align-items:center;gap:10px;margin-bottom:20px}
.logo{width:42px;height:42px;border-radius:13px;background:var(--accent);color:#fff;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:19px}
.bn{font-size:17px;font-weight:700;line-height:1.2}.bs{font-size:12.5px;color:var(--muted)}
ol.steps{display:flex;gap:6px;list-style:none;margin:0 0 20px;padding:0;flex-wrap:wrap}
ol.steps li{padding:4px 12px;border-radius:999px;background:#e6ecfa;color:var(--muted);font-weight:600;font-size:12.5px}
ol.steps li.on{background:var(--accent);color:#fff}ol.steps li.done{background:#ddf5e8;color:#0f6b40}
.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:24px 26px}
h1{margin:0 0 4px;font-size:22px}p.sub{margin:0 0 16px;color:var(--muted)}
label{display:block;font-weight:700;font-size:13px;color:#475467;margin-bottom:4px}
input[type=text],input[type=password],select{width:100%;height:44px;border:1px solid var(--line2);border-radius:12px;padding:0 12px;font:inherit;background:#fff}
.row{margin-bottom:14px}.grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}
.hint{font-size:12.5px;color:var(--muted);margin-top:4px}
.btn{display:inline-flex;align-items:center;justify-content:center;height:46px;padding:0 24px;border-radius:12px;border:1px solid var(--line2);background:#fff;font:inherit;font-weight:700;cursor:pointer;text-decoration:none;color:var(--ink)}
.btn.p{background:var(--accent);border-color:transparent;color:#fff}.btn[disabled]{opacity:.5;cursor:not-allowed}
.actions{display:flex;justify-content:space-between;margin-top:20px;gap:10px}
.err{background:#ffe3ea;color:#be123c;border-radius:12px;padding:10px 14px;margin-bottom:14px;font-weight:600}
.ok{background:#ddf5e8;color:#0f6b40;border-radius:12px;padding:10px 14px;margin-bottom:14px;font-weight:600}
table.chk{width:100%;border-collapse:collapse}table.chk td{padding:8px 0;border-top:1px solid #edf1fa}table.chk td:last-child{text-align:right;font-weight:700}
.good{color:#0f6b40}.bad{color:#be123c}.warn{color:#a04a07}
.presets{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:10px}
.presets label{border:1px solid var(--line2);border-radius:14px;padding:10px 12px;cursor:pointer;margin:0;font-weight:600;color:var(--ink)}
.presets input{margin-right:6px}.presets small{display:block;font-weight:400;color:var(--muted)}
.box{border:1px solid #ffd9a8;background:#fff8ec;border-radius:12px;padding:12px 14px;margin:14px 0}
@media(max-width:600px){.grid{grid-template-columns:1fr}.card{padding:18px 16px}}
</style></head><body><div class="wrap"><div class="brand"><div class="logo">d</div><div><div class="bn">dep-manage</div><div class="bs">교회 부서 관리 · 설치</div></div></div>';
    if ($step > 0) {
        echo '<ol class="steps">';
        foreach ($steps as $i => $s) {
            $n = $i + 1;
            echo '<li class="' . ($n < $step ? 'done' : ($n === $step ? 'on' : '')) . '">' . $n . '. ' . h($s) . '</li>';
        }
        echo '</ol>';
    }
    echo '<div class="card">' . $content . '</div></div></body></html>';
    exit;
}

// ===== 이미 설치된 경우 =====
if (is_file(DM_DATA . '/config.php')) {
    $fixed = dm_needs_finalize() ? dm_finalize_web() : 0;
    $cfg = require DM_DATA . '/config.php';
    $p = $cfg['prefix'];
    $migrated = 0;
    $migrateError = '';
    $raForm = '';
    $renamed = '';
    $_SESSION['up_csrf'] ??= bin2hex(random_bytes(16));
    $pdo0 = null;
    try {
        $pdo0 = new PDO(dm_dsn($cfg['db']), $cfg['db']['user'], $cfg['db']['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
        // raju-auth 를 찾지 못했을 때 앞글자·주소를 고쳐 적는 양식
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && hash_equals($_SESSION['up_csrf'], (string)($_POST['csrf'] ?? '')) && ($_POST['act'] ?? '') === 'raju') {
            $ap = trim((string)($_POST['au_prefix'] ?? 'au_'));
            $au = trim((string)($_POST['auth_url'] ?? '/auth'));
            if (valid_prefix($ap) && RajuAuthClient::isSafePath($au)) dm_ra_save_settings($pdo0, $p, $ap, $au);
        }
        $migrated = run_migrations($pdo0, $p, DM_ROOT . '/migrations');
        $ra = dm_ra_settings($pdo0, $p);
        if (dm_ra_problem($pdo0, $ra['prefix']) === '') {
            // 부서 관리를 통합 로그인 프로그램 목록에 등록(주소·버전)하고, 처음 한 번 가입 승인·교회 관리자를 사용 허가로 옮긴다.
            dm_ra_register($pdo0, $ra['prefix'], $base);
            dm_ra_link_accounts($pdo0, $p, $ra['prefix']);
            if ($pdo0->query("SELECT v FROM `{$p}settings` WHERE k = 'raju_grants_copied'")->fetchColumn() === false) {
                dm_ra_copy_grants($pdo0, $p, $ra['prefix']);
                dm_ra_set($pdo0, $p, 'raju_grants_copied', date('c'));
            }
        }
        $list = json_decode((string)$pdo0->query("SELECT v FROM `{$p}settings` WHERE k = 'raju_renamed'")->fetchColumn(), true);
        if ($list) {
            $renamed = '<div class="box"><b>아이디가 바뀐 사람이 있어요.</b> 통합 로그인에 같은 아이디를 쓰는 다른 사람이 있어서 새 아이디로 만들었어요. 비밀번호는 그대로예요. 본인에게 알려 주세요.<ul>'
                . implode('', array_map(fn($r) => '<li>' . h($r['name']) . ': ' . h($r['old']) . ' → <b>' . h($r['new']) . '</b></li>', $list)) . '</ul></div>';
        }
    } catch (Throwable $e) {
        $migrateError = '데이터베이스를 새 버전으로 바꾸지 못했어요. (' . h(preg_replace('/\s+/', ' ', mb_substr($e->getMessage(), 0, 200))) . ')';
        if ($pdo0) {
            $ra = dm_ra_settings($pdo0, $p);
            if (dm_ra_problem($pdo0, $ra['prefix']) !== '') {
                $raForm = '<form method="post"><input type="hidden" name="csrf" value="' . h($_SESSION['up_csrf']) . '"><input type="hidden" name="act" value="raju">'
                    . '<p class="sub">raju-auth 를 먼저 설치(또는 새 버전으로 올림)하고 이 화면을 다시 여세요. 앞글자나 주소가 기본값과 다르면 고쳐 적어 주세요.</p>'
                    . '<div class="grid"><div class="row"><label for="au_prefix">raju-auth 표 앞글자</label><input id="au_prefix" type="text" name="au_prefix" value="' . h($ra['prefix']) . '"></div>'
                    . '<div class="row"><label for="auth_url">raju-auth 주소</label><input id="auth_url" type="text" name="auth_url" value="' . h($ra['url']) . '"></div></div>'
                    . '<div class="actions"><span></span><button class="btn p" type="submit">다시 확인</button></div></form>';
            }
        }
    }
    page('이미 설치됨',
        ($fixed ? '<div class="ok">새 버전의 화면 파일 ' . $fixed . '개를 이 폴더에 맞게 마무리했어요.</div>' : '')
        . ($migrated ? '<div class="ok">데이터베이스를 새 버전으로 바꿨어요. (변경 ' . $migrated . '건)</div>' : '')
        . ($migrateError !== '' ? '<div class="err" role="alert">' . $migrateError . '</div>' . $raForm : '')
        . $renamed
        . '<h1>이미 설치되어 있어요</h1><p class="sub">이 프로그램은 설치가 끝났습니다. 다시 설치하려면 서버의 <b>data/config.php</b> 를 지운 뒤 이 화면을 다시 여세요. (데이터베이스의 자료는 지워지지 않습니다.)</p><p><a class="btn p" href="' . h($base) . '/">프로그램으로 가기</a></p>');
}

$S = &$_SESSION['inst'];
$S ??= ['step' => 1];
$S['csrf'] ??= bin2hex(random_bytes(16));
$error = '';

function csrf_field(): string { global $S; return '<input type="hidden" name="csrf" value="' . h($S['csrf']) . '">'; }

// ===== 환경 점검 =====
function checks(): array
{
    $c = [];
    $c[] = ['PHP 8.1 이상', PHP_VERSION, version_compare(PHP_VERSION, '8.1.0', '>='), true];
    foreach (['pdo_mysql' => 'PDO MySQL (데이터베이스)', 'mbstring' => 'mbstring (한글 처리)', 'json' => 'JSON'] as $e => $label) {
        $c[] = [$label, extension_loaded($e) ? '사용 가능' : '없음', extension_loaded($e), true];
    }
    $c[] = ['GD (사진 줄이기)', extension_loaded('gd') ? '사용 가능' : '없음 (사진 기능을 쓸 수 없어요)', extension_loaded('gd'), false];
    $c[] = ['data 폴더에 쓰기', is_writable(DM_DATA) ? '가능' : '불가능 (폴더 권한을 707 또는 777로 바꿔 주세요)', is_writable(DM_DATA), true];
    $c[] = ['마이그레이션 파일', is_dir(DM_ROOT . '/migrations') && migration_files(DM_ROOT . '/migrations') ? '있음' : '없음', is_dir(DM_ROOT . '/migrations') && (bool)migration_files(DM_ROOT . '/migrations'), true];
    return $c;
}

function connect(array $d): PDO
{
    return new PDO(dm_dsn($d), $d['user'], $d['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}

// ===== 입력 처리 =====
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($S['csrf'], (string)($_POST['csrf'] ?? ''))) {
        $error = '화면이 오래되었어요. 새로고침한 뒤 다시 시도해 주세요.';
    } else {
        $act = (string)($_POST['act'] ?? '');

        if ($act === 'back') {
            $S['step'] = max(1, (int)$S['step'] - 1);
        } elseif ($act === 'check') {
            $blocked = array_filter(checks(), fn($c) => $c[3] && !$c[2]);
            if ($blocked) $error = '필수 항목을 먼저 해결해 주세요.';
            else $S['step'] = 2;
        } elseif ($act === 'db') {
            $d = ['host' => trim((string)($_POST['host'] ?? '')), 'name' => trim((string)($_POST['name'] ?? '')), 'user' => trim((string)($_POST['user'] ?? '')), 'pass' => (string)($_POST['pass'] ?? '')];
            $prefix = trim((string)($_POST['prefix'] ?? 'dm_'));
            $S['db_form'] = ['host' => $d['host'], 'name' => $d['name'], 'user' => $d['user'], 'prefix' => $prefix];
            if ($d['host'] === '' || $d['name'] === '' || $d['user'] === '') $error = '접속 주소, 데이터베이스 이름, 아이디를 모두 입력해 주세요.';
            elseif (!valid_prefix($prefix)) $error = '접두어는 영문 소문자로 시작하고 밑줄(_)로 끝나게 써 주세요. 예: dm_';
            else {
                try {
                    $pdo = connect($d);
                    if (prefix_in_use($pdo, $prefix)) {
                        $error = "이 데이터베이스에 '{$prefix}' 로 시작하는 표가 이미 있어요. 다른 접두어를 쓰거나, 예전 설치 흔적이라면 직접 지운 뒤 다시 시도해 주세요. (기존 자료를 보호하려고 자동으로 덮어쓰지 않아요.)";
                    } else {
                        $S['db'] = $d;
                        $S['prefix'] = $prefix;
                        $S['step'] = 3;
                    }
                } catch (Throwable $e) {
                    $error = '데이터베이스에 연결하지 못했어요. 입력한 정보를 다시 확인해 주세요. (' . h(preg_replace('/\s+/', ' ', mb_substr($e->getMessage(), 0, 120))) . ')';
                }
            }
        } elseif ($act === 'org') {
            $S['org'] = [
                'church' => trim((string)($_POST['church'] ?? '')), 'preset' => (string)($_POST['preset'] ?? 'youth'),
                'dept' => trim((string)($_POST['dept'] ?? '')), 'pastor' => trim((string)($_POST['pastor'] ?? '')),
                'head' => trim((string)($_POST['head'] ?? '')), 'sample' => !empty($_POST['sample']),
            ];
            if ($S['org']['church'] === '' || mb_strlen($S['org']['church']) > 50) $error = '교회 이름을 입력해 주세요. (50자 이하)';
            elseif (!isset(presets()[$S['org']['preset']])) $error = '부서 종류를 골라 주세요.';
            else {
                if ($S['org']['dept'] === '') $S['org']['dept'] = presets()[$S['org']['preset']][0];
                $S['step'] = 4;
            }
        } elseif ($act === 'install') {
            $auPrefix = trim((string)($_POST['au_prefix'] ?? 'au_'));
            $authUrl = rtrim(trim((string)($_POST['auth_url'] ?? '/auth')), '/');
            $S['ra_form'] = ['au_prefix' => $auPrefix, 'auth_url' => $authUrl];
            if (!valid_prefix($auPrefix)) $error = 'raju-auth 표 앞글자는 영문 소문자로 시작하고 밑줄(_)로 끝나게 써 주세요. 예: au_';
            elseif (!RajuAuthClient::isSafePath($authUrl)) $error = 'raju-auth 주소는 / 로 시작하는 이 사이트 안의 주소로 써 주세요. 예: /auth';
            elseif (empty($S['db']) || empty($S['prefix']) || empty($S['org'])) $error = '앞 단계 입력이 사라졌어요. 처음부터 다시 진행해 주세요.';
            else {
                $pdo = null;
                $created = false;
                try {
                    $p = $S['prefix'];
                    $pdo = connect($S['db']);
                    if (prefix_in_use($pdo, $p)) throw new RuntimeException('이미 같은 접두어의 표가 있어요. 2단계에서 다시 시도해 주세요.');
                    if (($why = dm_ra_problem($pdo, $auPrefix)) !== '') throw new RuntimeException($why);
                    $created = true;
                    $GLOBALS['dm_ra_install'] = ['prefix' => $auPrefix, 'url' => $authUrl];
                    run_migrations($pdo, $p, DM_ROOT . '/migrations');
                    dm_ra_save_settings($pdo, $p, $auPrefix, $authUrl);

                    $org = $S['org'];
                    [$pname, , $terms, $grades] = presets()[$org['preset']];
                    $terms['department'] = $org['dept'];
                    $set = $pdo->prepare("INSERT INTO `{$p}settings` (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)");
                    $set->execute(['church_name', json_encode($org['church'], JSON_UNESCAPED_UNICODE)]);
                    $set->execute(['fonts', json_encode(['title' => 'noto-sans', 'menu' => 'noto-sans', 'body' => 'noto-sans'])]);
                    $set->execute(['installed_at', json_encode(date('c'))]);

                    $pdo->prepare("INSERT INTO `{$p}departments` (name, pastor_name, head_name, terms, sort) VALUES (?,?,?,?,1)")
                        ->execute([$org['dept'], $org['pastor'], $org['head'], json_encode($terms, JSON_UNESCAPED_UNICODE)]);
                    $deptId = (int)$pdo->lastInsertId();
                    $insCf = $pdo->prepare("INSERT INTO `{$p}custom_fields` (department_id, entity, label, field_type, options, sort) VALUES (?, 'student', ?, ?, ?, ?)");
                    $insCf->execute([$deptId, '알레르기 · 건강 유의사항', 'longtext', null, 0]);
                    $insCf->execute([$deptId, '사진 · 개인정보 이용 동의', 'select', json_encode(['동의', '일부 동의', '미동의', '확인 전'], JSON_UNESCAPED_UNICODE), 1]);
                    $tones = ['중1' => 'blue', '중2' => 'green', '중3' => 'orange', '고1' => 'pink', '고2' => 'violet', '고3' => 'teal', '졸업' => 'slate'];
                    $cycle = ['blue', 'green', 'orange', 'pink', 'violet', 'teal', 'sky', 'amber'];
                    $ci = 0;
                    $prev = null;
                    $insG = $pdo->prepare("INSERT INTO `{$p}grade_levels` (department_id, label, tone, sort, is_graduate) VALUES (?,?,?,?,?)");
                    foreach ($grades as $i => $label) {
                        $grad = $label === '졸업';
                        $tone = $tones[$label] ?? ($grad ? 'slate' : (str_starts_with($label, '예비') ? null : $cycle[$ci++ % 8]));
                        $insG->execute([$deptId, $label, $tone, $i, $grad ? 1 : 0]);
                        $gid = (int)$pdo->lastInsertId();
                        if ($prev) $pdo->prepare("UPDATE `{$p}grade_levels` SET next_id = ? WHERE id = ?")->execute([$gid, $prev]);
                        $prev = $gid;
                    }

                    // 계정은 raju-auth 가 맡는다. 프로그램 목록에 등록하면 raju-auth 최고관리자가 교회 관리자로 바로 들어온다.
                    dm_ra_register($pdo, $auPrefix, $base);
                    dm_ra_set($pdo, $p, 'raju_grants_copied', date('c'));

                    if ($org['sample'] && $grades) {
                        sample_seed_department($pdo, $p, $deptId, true);
                        $young = sample_create_young_department($pdo, $p);
                        sample_seed_department($pdo, $p, $young);
                    }

                    // 마지막에 설정 파일을 만든다. 이 파일이 있어야 "설치됨"으로 본다.
                    $config = ['db' => $S['db'], 'prefix' => $p, 'secret' => bin2hex(random_bytes(32)), 'installed_at' => date('c')];
                    if (file_put_contents(DM_DATA . '/config.php', "<?php\nreturn " . var_export($config, true) . ";\n", LOCK_EX) === false) {
                        throw new RuntimeException('data/config.php 를 만들지 못했어요. data 폴더의 쓰기 권한을 확인해 주세요.');
                    }
                    @chmod(DM_DATA . '/config.php', 0600);
                    dm_finalize_web();
                    $S['done'] = ['sample' => (bool)($org['sample'] && $grades)];
                    $S['step'] = 5;
                } catch (Throwable $e) {
                    // 이번 시도에서 만든 표만 정리해서 처음부터 다시 할 수 있게 한다.
                    if ($pdo && $created) {
                        try {
                            $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
                            foreach ($pdo->query('SHOW TABLES LIKE ' . $pdo->quote(str_replace('_', '\\_', $S['prefix']) . '%'))->fetchAll(PDO::FETCH_COLUMN) as $tbl) {
                                $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', $tbl) . '`');
                            }
                            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
                        } catch (Throwable) {
                        }
                    }
                    @file_put_contents(DM_DATA . '/install-error.log', date('c') . ' ' . $e->getMessage() . "\n", FILE_APPEND);
                    $error = '설치하는 중 문제가 생겼어요: ' . h(preg_replace('/\s+/', ' ', mb_substr($e->getMessage(), 0, 200))) . ' (이번에 만든 표는 정리했어요. 다시 시도할 수 있어요.)';
                }
            }
        }
    }
}

$step = (int)$S['step'];
$err = $error !== '' ? '<div class="err" role="alert">' . $error . '</div>' : '';

// ===== 화면 =====
if ($step === 1) {
    $rows = '';
    $blocked = false;
    foreach (checks() as [$label, $value, $okk, $must]) {
        if ($must && !$okk) $blocked = true;
        $cls = $okk ? 'good' : ($must ? 'bad' : 'warn');
        $rows .= '<tr><td>' . h($label) . '</td><td class="' . $cls . '">' . h((string)$value) . ($okk ? ' ✓' : '') . '</td></tr>';
    }
    page('환경 점검', $err . '<h1>환경을 점검해요</h1><p class="sub">이 서버에서 프로그램이 동작할 수 있는지 확인합니다.</p><table class="chk">' . $rows . '</table>'
        . '<form method="post">' . csrf_field() . '<input type="hidden" name="act" value="check"><div class="actions"><span></span><button class="btn p" type="submit"' . ($blocked ? ' disabled' : '') . '>다음: 데이터베이스</button></div></form>', 1);
}

if ($step === 2) {
    $f = $S['db_form'] ?? ['host' => 'localhost', 'name' => '', 'user' => '', 'prefix' => 'dm_'];
    page('데이터베이스', $err . '<h1>데이터베이스를 연결해요</h1><p class="sub">호스팅의 MariaDB(MySQL) 접속 정보를 입력하세요. 카페24는 보통 접속 주소가 <b>localhost</b>이고, 데이터베이스 이름과 아이디가 계정 아이디와 같아요.</p>'
        . '<form method="post" autocomplete="off">' . csrf_field() . '<input type="hidden" name="act" value="db">'
        . '<div class="grid"><div class="row"><label for="host">접속 주소</label><input id="host" type="text" name="host" value="' . h($f['host']) . '"></div><div class="row"><label for="name">데이터베이스 이름</label><input id="name" type="text" name="name" value="' . h($f['name']) . '"></div></div>'
        . '<div class="grid"><div class="row"><label for="user">아이디</label><input id="user" type="text" name="user" value="' . h($f['user']) . '"></div><div class="row"><label for="pass">비밀번호</label><input id="pass" type="password" name="pass" autocomplete="new-password"></div></div>'
        . '<div class="row"><label for="prefix">표 이름 접두어</label><input id="prefix" type="text" name="prefix" value="' . h($f['prefix']) . '" style="max-width:200px"><div class="hint">이 데이터베이스에 다른 프로그램의 자료가 있어도 섞이지 않도록, 이 프로그램의 모든 표 이름 앞에 붙는 글자예요. 기본값 <b>dm_</b> 그대로 쓰면 돼요.</div></div>'
        . '<div class="actions"><button class="btn" type="submit" name="act" value="back" formnovalidate>이전</button><button class="btn p" type="submit">연결 확인하고 다음</button></div></form>', 2);
}

if ($step === 3) {
    $o = $S['org'] ?? ['church' => '', 'preset' => 'youth', 'dept' => '', 'pastor' => '', 'head' => '', 'sample' => false];
    $cards = '';
    foreach (presets() as $key => [$pname, $range]) {
        $cards .= '<label><input type="radio" name="preset" value="' . h($key) . '"' . ($o['preset'] === $key ? ' checked' : '') . '>' . h($pname) . '<small>' . h($range) . '</small></label>';
    }
    page('교회 · 부서', $err . '<h1>교회와 첫 부서를 정해요</h1><p class="sub">부서 종류를 고르면 학년 단계와 용어가 자동으로 채워져요. 나머지 부서는 설치한 뒤에 추가할 수 있어요.</p>'
        . '<form method="post">' . csrf_field() . '<input type="hidden" name="act" value="org">'
        . '<div class="row"><label for="church">교회 이름</label><input id="church" type="text" name="church" value="' . h($o['church']) . '" placeholder="예: 은혜교회"></div>'
        . '<div class="row"><label>부서 종류</label><div class="presets">' . $cards . '</div></div>'
        . '<div class="grid"><div class="row"><label for="dept">부서 이름</label><input id="dept" type="text" name="dept" value="' . h($o['dept']) . '" placeholder="비우면 부서 종류 이름을 써요"></div><div class="row"><label for="pastor">담당 교역자</label><input id="pastor" type="text" name="pastor" value="' . h($o['pastor']) . '" placeholder="예: 김은혜 목사"></div></div>'
        . '<div class="row"><label for="head">부장 · 부서장</label><input id="head" type="text" name="head" value="' . h($o['head']) . '" placeholder="예: 박성실 집사" style="max-width:320px"></div>'
        . '<div class="box"><label style="display:flex;gap:8px;align-items:flex-start;margin:0;color:var(--ink)"><input type="checkbox" name="sample" value="1"' . (!empty($o['sample']) ? ' checked' : '') . ' style="margin-top:4px"><span>샘플 데이터로 시작해 보기<div class="hint" style="font-weight:400">가상의 학생·교사·출석·심방 자료를 넣어서 화면을 눈으로 확인할 수 있어요. 나중에 설정 → 데이터에서 <b>샘플 데이터 삭제</b> 버튼으로 한 번에 지울 수 있고, 직접 입력한 자료는 그대로 남아요.</div></span></label></div>'
        . '<div class="actions"><button class="btn" type="submit" name="act" value="back" formnovalidate>이전</button><button class="btn p" type="submit">다음: 통합 로그인</button></div></form>', 3);
}

if ($step === 4) {
    $parent = substr($base, 0, (int)strrpos($base, '/'));
    $r = $S['ra_form'] ?? ['au_prefix' => 'au_', 'auth_url' => $parent . '/auth'];
    page('통합 로그인', $err . '<h1>통합 로그인(raju-auth)과 연결해요</h1><p class="sub">부서 관리는 계정을 따로 두지 않고 <b>raju-auth</b> 로그인을 함께 씁니다. raju-auth 최고관리자(또는 부서 관리 책임자)로 들어오면 교회 관리자가 됩니다. 다른 사람은 부서 관리의 초대 링크를 받거나, raju-auth 에서 사용 허가를 받은 뒤 부서 역할을 받습니다.</p>'
        . '<form method="post" autocomplete="off">' . csrf_field() . '<input type="hidden" name="act" value="install">'
        . '<div class="grid"><div class="row"><label for="au_prefix">raju-auth 표 앞글자</label><input id="au_prefix" type="text" name="au_prefix" value="' . h($r['au_prefix']) . '"><div class="hint">raju-auth 설치 때 정한 값 (기본 au_)</div></div>'
        . '<div class="row"><label for="auth_url">raju-auth 주소</label><input id="auth_url" type="text" name="auth_url" value="' . h($r['auth_url']) . '"><div class="hint">예: /auth</div></div></div>'
        . '<div class="actions"><button class="btn" type="submit" name="act" value="back" formnovalidate>이전</button><button class="btn p" type="submit">설치하기</button></div></form>', 4);
}

// 5단계: 완료
$sample = !empty($S['done']['sample']);
unset($_SESSION['inst']);
page('완료', '<h1>설치가 끝났어요</h1><div class="ok">데이터베이스 표를 만들고 통합 로그인과 연결했어요.</div>'
    . ($sample ? '<p class="sub">샘플 데이터가 들어 있어요. 설정 → 데이터에서 언제든 지울 수 있어요.</p>' : '')
    . '<p class="sub">부서 관리를 raju-auth 프로그램 목록에 등록했어요. raju-auth 최고관리자 계정으로 들어오면 교회 관리자예요. 보안을 위해 이 설치 화면은 앞으로 열리지 않아요.</p>'
    . '<p><a class="btn p" href="' . h($base) . '/">로그인하러 가기</a></p>', 5);
