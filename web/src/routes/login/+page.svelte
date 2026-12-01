<script lang="ts">
	// 로그인은 통합 로그인(raju-auth)이 맡는다. 여기는 그쪽으로 넘기는 곳이고, 속한 부서가 없는 사람에게 안내한다.
	import { onMount } from 'svelte';
	import { goto } from '$app/navigation';
	import { listDepartments } from '$lib/api';
	import ChurchLogo from '$lib/components/ChurchLogo.svelte';
	import { doLogout, loadSession, session } from '$lib/session.svelte';
	import { url } from '$lib/url';

	let { data } = $props();
	let noDept = $state(false);
	let failed = $state(false);

	async function check() {
		failed = false;
		// 로그인이 필요하면 loadSession 안에서 통합 로그인으로 넘어간다.
		if (!(await loadSession())) return void (failed = true);
		const depts = await listDepartments().catch(() => null);
		if (depts === null) failed = true;
		else if (depts.length) await goto(url('/'));
		else noDept = true;
	}
	onMount(check);
</script>

<svelte:head><title>로그인 · {data.church.name}</title></svelte:head>

<main class="wrap">
	<span class="deco d1" aria-hidden="true"></span>
	<span class="deco d2" aria-hidden="true"></span>
	<span class="deco d3" aria-hidden="true"></span>
	<span class="deco d4" aria-hidden="true"></span>
	<span class="deco d5" aria-hidden="true"></span>
	<span class="deco d6" aria-hidden="true"></span>

	<div class="card box">
		<div class="brand">
			<ChurchLogo name={data.church.name} logo={data.church.logo} size={56} />
			<div>
				<h1>{data.church.name}</h1>
				<p class="muted">부서 관리 시스템</p>
			</div>
		</div>

		{#if noDept}
			<div class="notice" role="status">
				<p><b>{session.user?.name}</b>님, 아직 속한 부서가 없어요. 부서 관리자나 교회 관리자에게 부서 배정을 요청해 주세요.</p>
				<button class="btn btn-primary" onclick={check}>다시 확인</button>
				{#if session.authHome}<a class="btn" href={session.authHome}>다른 프로그램</a>{/if}
				<button class="btn" onclick={doLogout}>로그아웃</button>
			</div>
		{:else if failed}
			<div class="notice" role="alert">
				<p>로그인 상태를 확인하지 못했어요. 새 버전을 올린 직후라면 관리자가 <b>설치 화면(/install/)</b>을 한 번 열어야 해요.</p>
				<button class="btn" onclick={check}>다시 시도</button>
			</div>
		{:else}
			<p class="muted">통합 로그인 화면으로 가는 중…</p>
		{/if}
	</div>
</main>

<style>
	.wrap { position: relative; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 24px; overflow: hidden; }
	.box { position: relative; width: 100%; max-width: 400px; padding: 32px 30px 26px; border-radius: 22px; box-shadow: 0 8px 24px rgba(37, 99, 235, 0.1); display: flex; flex-direction: column; gap: 20px; }
	.brand { display: flex; flex-direction: column; align-items: center; gap: 10px; text-align: center; }
	h1 { font-size: 21px; font-weight: 700; line-height: 1.3; }
	.notice { background: #fff8ec; border: 1px solid #ffd9a8; border-radius: 12px; padding: 14px; display: flex; flex-direction: column; gap: 10px; align-items: flex-start; }
	button:disabled { opacity: 0.6; cursor: default; }

	.deco { position: absolute; display: block; }
	.d1 { left: -40px; top: -30px; width: 150px; height: 150px; border-radius: 50%; background: #daf1fc; }
	.d2 { left: 70px; top: 70px; width: 46px; height: 46px; border-radius: 14px; background: #ffe3ee; }
	.d3 { right: -30px; top: 50px; width: 120px; height: 120px; border-radius: 36px; background: #ffebd0; }
	.d4 { left: -20px; bottom: 60px; width: 110px; height: 110px; border-radius: 34px; background: #ece5ff; }
	.d5 { right: -50px; bottom: -40px; width: 170px; height: 170px; border-radius: 50%; background: #d9f5f1; }
	.d6 { right: 110px; bottom: 30px; width: 44px; height: 44px; border-radius: 14px; background: #e3ecff; }
</style>
