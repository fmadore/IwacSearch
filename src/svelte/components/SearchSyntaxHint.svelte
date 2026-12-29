<script lang="ts">
  import { useI18n } from '../lib/i18nContext';

  const { id }: { id: string } = $props();
  const { t } = useI18n();
</script>

<details class="iwac-syntax">
  <summary>{t('search_syntax_toggle')}</summary>
  <p {id}>{t('search_syntax_hint')}</p>
</details>

<style>
  .iwac-syntax {
    margin-top: calc(-1 * var(--space-3, 0.75rem));
    color: var(--ink-light, #3f4349);
    font-size: var(--text-xs, 0.8125rem);
  }
  .iwac-syntax summary {
    cursor: pointer;
    line-height: var(--size-control-lg, 2.75rem);
  }
</style>
