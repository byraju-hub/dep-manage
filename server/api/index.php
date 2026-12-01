<?php
declare(strict_types=1);

// 모든 API 요청이 들어오는 곳. api/.htaccess 가 존재하지 않는 주소를 이 파일로 넘긴다.
// 주소 모양: /api/v1/...  (사이트를 서브폴더에 설치하면 앞에 그 폴더가 붙는다. 예: /dm/api/v1/...)

require __DIR__ . '/lib/bootstrap.php';

// 이 파일이 놓인 폴더(예: /dm/api)를 뺀 나머지가 API 경로다.
$uri = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$base = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/');
$path = substr($uri, strlen($base));
if (!str_starts_with($path, '/v1/')) {
    json_fail('not_found', '찾을 수 없는 주소입니다.', 404);
}
$path = rtrim(substr($path, 3), '/') ?: '/';

// 설치 전에는 상태 확인만 대답한다.
if (!dm_config()) {
    if ($path === '/system/status') json_out(['installed' => false, 'version' => DM_VERSION]);
    json_fail('not_installed', '아직 설치되지 않았습니다.', 503);
}

require __DIR__ . '/lib/migrate.php';
require __DIR__ . '/lib/sample.php';
require __DIR__ . '/lib/photos.php';
require __DIR__ . '/lib/custom.php';
foreach (['system', 'auth', 'orgs', 'people', 'activity', 'files', 'extra', 'custom', 'modules'] as $c) {
    require __DIR__ . '/controllers/' . $c . '.php';
}

// 새 버전 파일을 올렸는데 /install/ 을 아직 열지 않아 데이터베이스가 옛 구조이면, 오류가 나기 전에 안내한다.
if (current_schema_version(db(), dm_config()['prefix']) < latest_schema_version(DM_ROOT . '/migrations') && !in_array($path, ['/system/status', '/church'], true)) {
    json_fail('update_pending', '새 버전 파일이 올라왔지만 아직 마무리하지 않았습니다. 관리자가 주소창에 ' . rtrim(dm_app_home(), '/') . '/install/ 을 한 번 열어야 쓸 수 있어요.', 503);
}

dispatch($path);
