<script lang="ts">
  import googleMark from './google-mark.png';
  import fontLicenseUrl from './google-sans-OFL.txt?url';

  let { label, disabled = false, onclick }: {
    label: string;
    disabled?: boolean;
    onclick: () => void | Promise<void>;
  } = $props();
</script>

<button class="google-brand" type="button" data-font-license={fontLicenseUrl} {disabled} {onclick}>
  <img src={googleMark} alt="" width="20" height="20" />
  <span>{label}</span>
</button>

<style>
  @font-face {
    font-family: 'SymSvel Google Sans';
    font-style: normal;
    font-weight: 500;
    font-display: swap;
    src: url('./google-sans-latin-500-normal.woff2') format('woff2');
  }
  .google-brand {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 10px;
    width: 100%;
    min-height: 40px;
    box-sizing: border-box;
    padding: 9px 12px;
    border: 1px solid #747775;
    border-radius: 4px;
    background: #fff;
    color: #1f1f1f;
    font-family: 'SymSvel Google Sans', Arial, sans-serif;
    font-size: 14px;
    font-weight: 500;
    line-height: 20px;
    cursor: pointer;
  }
  .google-brand img {
    display: block;
    flex: 0 0 20px;
    width: 20px;
    height: 20px;
    object-fit: contain;
  }
  .google-brand:focus-visible {
    outline: 2px solid #1a73e8;
    outline-offset: 2px;
  }
  .google-brand:disabled {
    cursor: not-allowed;
  }
</style>
