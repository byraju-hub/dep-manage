<script lang="ts">
	// 옛 초대 코드 주소(/join?code=…)로 온 사람에게 안내한다. 초대는 통합 로그인의 초대 링크로 바뀌었다.
	import { url } from '$lib/url';
</script>

<svelte:head><title>초대 링크 안내</title></svelte:head>

<main class="wrap">
	<div class="card box">
		<h1>초대 방식이 바뀌었어요</h1>
		<p>초대 코드는 더 쓰지 않아요. 부서 관리자에게 <b>새 초대 링크</b>를 요청해 주세요.</p>
		<a class="btn btn-primary" href={url('/')}>첫 화면으로</a>
	</div>
</main>

<style>
	.wrap { min-height: 100dvh; display: grid; place-items: center; padding: 24px; }
	.box { max-width: 420px; padding: 28px; display: flex; flex-direction: column; gap: 14px; }
	h1 { font-size: 22px; }
</style>
