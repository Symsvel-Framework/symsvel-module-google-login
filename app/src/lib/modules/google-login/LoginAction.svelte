<script lang="ts">
  import { onMount } from 'svelte';
  import { api } from '#lib/api/client.js';
  import { uiLanguage } from '#lib/api/locales.js';
  import { browserProof, prepareRedirect } from './flow';
  import { googleLabels } from './labels';
  import GoogleActionButton from './GoogleActionButton.svelte';

  let { disabled, onBusyChange }: { disabled: boolean; onBusyChange: (value: boolean) => void } = $props();
  let enabled = $state(false);
  let busy = $state(false);
  let error = $state(false);
  const t = $derived(googleLabels($uiLanguage ?? (typeof navigator === 'undefined' ? 'en' : navigator.language)));

  onMount(() => {
    let active = true;
    void api<{ enabled: boolean }>('/apiopen/google-login/status', { method: 'POST', public: true })
      .then(result => { if (active) enabled = result.enabled === true; }).catch(() => {});
    return () => { active = false; };
  });

  async function start(): Promise<void> {
    if (disabled || busy || !enabled) return;
    busy = true; error = false; onBusyChange(true);
    try {
      const proof = browserProof();
      const result = await api<{ authorization_url: string }>('/apiopen/google-login/start', {
        method: 'POST', public: true, body: JSON.stringify({ browser_proof: proof })
      });
      const url = prepareRedirect(result.authorization_url, proof, 'login', location.origin, sessionStorage);
      location.assign(url.href);
    } catch {
      error = true; busy = false; onBusyChange(false);
    }
  }
</script>

{#if enabled}
  <div class="form google-login">
    <GoogleActionButton disabled={disabled || busy} onclick={start} label={busy ? t.connecting : t.continue} />
    {#if error}<p class="alert" role="alert">{t.failed}</p>{/if}
  </div>
{/if}

<style>
  .google-login { margin-top: 1rem; }
</style>
