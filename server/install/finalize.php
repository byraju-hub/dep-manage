<?php
declare(strict_types=1);

// 배포용 zip 은 주소의 앞부분(설치 폴더)을 모르는 채로 만들어져 있어서, 설치할 때 실제 폴더 이름으로 바꿔 넣는다.
// 새 버전 zip 을 덮어쓴 뒤에도 이 화면을 한 번 열면 같은 작업이 다시 된다. 몇 번을 해도 결과가 같다.

const DM_PLACEHOLDER = '/__DM_BASE__';

/** 사이트마다 다른 <head> 내용(탭 이름·아이콘 등)은 소스에 적지 않고 data/head.html 에 둔다.
 *  data 폴더는 새 버전을 덮어써도 남으므로, 파일이 있으면 설치 마무리 때 화면 파일에 끼워 넣는다. */
const DM_HEAD_MARK = '<!-- site-head -->';

function dm_site_head(): string
{
    $f = DM_ROOT . '/data/head.html';
    if (!is_file($f)) return '';
    return trim(preg_replace('/^\xEF\xBB\xBF/', '', (string)file_get_contents($f)));
}

/** 주소가 http:// 로 들어오면 https:// 로 보내는 규칙. 비밀번호와 교인 정보가 암호화 없이 오가지 않게 한다.
 *  내 컴퓨터(localhost)에서 시험할 때는 건드리지 않고, 호스팅 앞단이 https 를 처리하는 경우(X-Forwarded-Proto)도 인정한다. */
const DM_HTTPS_RULES = "# dep-manage-https: http 로 들어오면 https 로\n"
    . "RewriteCond %{HTTPS} !=on\n"
    . "RewriteCond %{HTTP:X-Forwarded-Proto} !=https\n"
    . "RewriteCond %{HTTP_HOST} !^(localhost|127\\.0\\.0\\.1)(:\\d+)?$ [NC]\n"
    . "RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]\n";

/** 이 설치 화면이 있는 폴더의 주소. 사이트 맨 위에 설치했다면 빈 문자열. 예: /dm */
function dm_base_path(): string
{
    return rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/install/index.php')), '/');
}

/** 아직 바꾸지 않은 파일이 있는가 (zip 을 새로 풀었거나 처음 설치한 직후) */
function dm_needs_finalize(): bool
{
    $index = DM_ROOT . '/index.html';
    if (!is_file($index)) return false;
    $ht = DM_ROOT . '/.htaccess';
    $html = (string)file_get_contents($index);
    if (dm_site_head() !== '' && !str_contains($html, DM_HEAD_MARK)) return true;
    return str_contains($html, DM_PLACEHOLDER) || !is_file($ht) || !str_contains((string)file_get_contents($ht), 'dep-manage-https');
}

/** 화면 파일 안의 자리표시자를 실제 폴더 주소로 바꾸고, 주소 처리용 .htaccess 를 만든다. 바꾼 파일 수를 돌려준다. */
function dm_finalize_web(): int
{
    $base = dm_base_path();
    $changed = 0;
    $skip = ['api', 'data', 'migrations', 'install'];
    $ext = ['html', 'js', 'css', 'json', 'svg', 'txt', 'webmanifest', 'map'];
    $it = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator(DM_ROOT, FilesystemIterator::SKIP_DOTS),
        function (SplFileInfo $f) use ($skip) {
            // 맨 위 폴더 바로 아래의 서버용 폴더는 건드리지 않는다.
            if ($f->isDir() && $f->getPath() === DM_ROOT && in_array($f->getFilename(), $skip, true)) return false;
            return true;
        }
    ));
    foreach ($it as $f) {
        if (!$f->isFile() || !in_array(strtolower($f->getExtension()), $ext, true)) continue;
        $s = file_get_contents($f->getPathname());
        if ($s === false || !str_contains($s, DM_PLACEHOLDER)) continue;
        if (file_put_contents($f->getPathname(), str_replace(DM_PLACEHOLDER, $base, $s), LOCK_EX) !== false) $changed++;
    }

    // 사이트 전용 <head> 내용: 글자 인코딩 줄 바로 아래에 한 번만 넣는다.
    $head = dm_site_head();
    $index = DM_ROOT . '/index.html';
    if ($head !== '' && is_file($index)) {
        $html = (string)file_get_contents($index);
        if (!str_contains($html, DM_HEAD_MARK)) {
            $new = preg_replace_callback('/<meta charset=[^>]*>/i', fn($m) => $m[0] . "\n" . DM_HEAD_MARK . "\n" . $head, $html, 1, $n);
            if ($n === 1 && file_put_contents($index, $new, LOCK_EX) !== false) $changed++;
        }
    }

    // 주소 처리 규칙. 이미 있으면(직접 고친 경우 포함) 건드리지 않는다.
    $ht = DM_ROOT . '/.htaccess';
    if (!is_file($ht)) {
        $rules = "# dep-manage: 화면(SPA) 주소 처리\n"
            . "RewriteEngine On\n"
            . 'RewriteBase ' . $base . "/\n"
            . DM_HTTPS_RULES
            . "RewriteCond %{REQUEST_FILENAME} !-f\n"
            . "RewriteCond %{REQUEST_FILENAME} !-d\n"
            . "RewriteRule ^ index.html [L]\n\n"
            . "<IfModule mod_headers.c>\n"
            . "  Header always set X-Frame-Options \"SAMEORIGIN\"\n  Header always set X-Content-Type-Options \"nosniff\"\n  Header always set Referrer-Policy \"same-origin\"\n"
            . "  <FilesMatch \"\.html$\">\n    Header set Cache-Control \"no-cache\"\n  </FilesMatch>\n"
            . "</IfModule>\n";
        @file_put_contents($ht, $rules, LOCK_EX);
    } elseif (!str_contains((string)file_get_contents($ht), 'dep-manage-https')) {
        // 예전 버전이 만든 규칙에는 https 이동이 없다. RewriteEngine 바로 아래에 끼워 넣고, 나머지(직접 고친 부분)는 그대로 둔다.
        $cur = (string)file_get_contents($ht);
        $new = preg_replace('/^RewriteEngine On\R/mi', '$0' . addcslashes(DM_HTTPS_RULES, '\\$'), $cur, 1, $n);
        if ($n === 1) @file_put_contents($ht, $new, LOCK_EX);
    }
    return $changed;
}
