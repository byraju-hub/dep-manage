<?php
declare(strict_types=1);

// raju-auth(통합 로그인)로 전환. 계정·비밀번호·사용 허가는 raju-auth 가 맡고, dm_users 는 부서 역할의 주인만 둔다.
//  1) raju-auth(연결 규칙 4 이상)가 같은 DB 에 있는지 먼저 확인한다. 없으면 아무것도 바꾸지 않고 멈춘다.
//  2) dm_users 에 raju-auth 계정 번호(account_id)를 더하고 계정과 잇는다(아이디와 이름이 같은 사람). 없으면 비밀번호 해시째 만든다.
//  password_hash·is_owner·status·must_change_password 열과 invites 표는 한 버전 동안 남겨 둔다(되돌리기용).
//  가입 승인을 사용 허가로 옮기는 일과 프로그램 등록은 설치 화면이 한다(폴더 주소가 필요해서).

require_once dirname(__DIR__) . '/api/lib/rajuauth.php';

return [
    function (PDO $pdo, string $p): void {
        $why = dm_ra_problem($pdo, dm_ra_settings($pdo, $p)['prefix']);
        if ($why !== '') throw new RuntimeException($why);
    },
    "ALTER TABLE `{p}users` ADD COLUMN account_id INT UNSIGNED NULL AFTER id, ADD UNIQUE KEY uniq_account (account_id)",
    "ALTER TABLE `{p}users` MODIFY password_hash VARCHAR(255) NOT NULL DEFAULT ''",
    function (PDO $pdo, string $p): void {
        $renamed = dm_ra_link_accounts($pdo, $p, dm_ra_settings($pdo, $p)['prefix']);
        if ($renamed) dm_ra_set($pdo, $p, 'raju_renamed', $renamed);
    },
];
