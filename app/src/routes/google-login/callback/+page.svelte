<script lang="ts">
  import { onMount } from 'svelte';
  import { goto, replaceState } from '$app/navigation';
  import { resolve } from '$app/paths';
  import { currentApp, loginExternalApp, SecondFactorRequired, appApi } from '#lib/api/session.js';
  import { uiLanguage } from '#lib/api/locales.js';
  import { getProjectBrand } from '#lib/branding.js';
  import { readCallback, type Callback } from '#lib/modules/google-login/flow.js';
  import { googleLabels } from '#lib/modules/google-login/labels.js';

  const brand = getProjectBrand();
  const t = $derived(googleLabels($uiLanguage ?? (typeof navigator === 'undefined' ? 'en' : navigator.language)));
  let pending: Callback | null = null;
  let stage = $state<'loading' | 'confirm' | 'error' | 'linked'>('loading');
  let password = $state('');
  let factor = $state('');
  let busy = $state(false);
  const profileHref = resolve('/').replace(/\/$/, '') + '/profile?tab=security';

  onMount(() => {
    const url = new URL(location.href);
    try {
      // Clear every query parameter and fragment before any provider/module request.
      // Preserve the actual deployment path; only remove query and fragment.
      // eslint-disable-next-line svelte/no-navigation-without-resolve
      replaceState(url.pathname, {});
      pending = readCallback(url, sessionStorage);
    } catch { stage = 'error'; return; }
    if (!pending) { stage = 'error'; return; }
    void finish(pending);
  });

  async function finish(callback: Callback): Promise<void> {
    if (callback.mode === 'link') {
      if (await currentApp()) stage = 'confirm';
      else { pending = null; stage = 'error'; }
      return;
    }
    pending = null;
    try {
      await loginExternalApp('google', callback.code, callback.state, callback.proof);
      await goto(resolve('/dashboard'), { replaceState: true });
    } catch (cause) {
      if (cause instanceof SecondFactorRequired) {
        // eslint-disable-next-line svelte/no-navigation-without-resolve
        await goto(resolve('/').replace(/\/$/, '') + '/two-factor', { replaceState: true });
      } else stage = 'error';
    }
  }

  async function confirm(event: SubmitEvent): Promise<void> {
    event.preventDefault();
    if (!pending || busy) return;
    busy = true;
    const callback = pending;
    pending = null;
    try {
      const result = await appApi<{ status: string }>('/api/google-login/profile/complete', {
        method: 'POST',
        body: JSON.stringify({ code: callback.code, state: callback.state, browser_proof: callback.proof,
          password, factor_code: factor.trim() || null })
      });
      stage = result.status === 'linked' ? 'linked' : 'error';
    } catch { stage = 'error'; }
    finally { password = ''; factor = ''; busy = false; }
  }
</script>

<svelte:head><title>{t.title} | {$brand} App</title><meta name="referrer" content="no-referrer" /></svelte:head>
<main class="auth-shell">
  <section class="auth-card">
    <header><strong>{$brand}</strong><span>App</span></header>
    <h1>{t.title}</h1>
    {#if stage === 'loading'}
      <p role="status">{t.connecting}</p>
    {:else if stage === 'confirm'}
      <h2>{t.confirm}</h2>
      <form class="form" onsubmit={confirm}>
        <label for="google-password">{t.password}</label>
        <input id="google-password" type="password" autocomplete="current-password" required bind:value={password} disabled={busy} />
        <label for="google-factor">{t.factor}</label>
        <input id="google-factor" autocomplete="one-time-code" bind:value={factor} disabled={busy} maxlength="32" />
        <button type="submit" disabled={busy}>{busy ? t.connecting : t.submit}</button>
      </form>
      <!-- eslint-disable-next-line svelte/no-navigation-without-resolve -->
      <p><a href={profileHref}>{t.cancelled}</a></p>
    {:else if stage === 'linked'}
      <p role="status">{t.linked}</p>
      <!-- eslint-disable-next-line svelte/no-navigation-without-resolve -->
      <p><a href={profileHref}>{t.profile}</a></p>
    {:else}
      <p class="alert" role="alert">{t.failed}</p>
      <p><a href={resolve('/login')}>{t.back}</a></p>
    {/if}
  </section>
</main>
