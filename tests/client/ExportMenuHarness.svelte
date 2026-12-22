<script lang="ts">
  /** The export menu under an English surface, for tests/client/exportMenu.test.ts. */
  import type { ComponentProps } from 'svelte';
  import { provideI18n } from '../../src/svelte/lib/i18nContext';
  import ExportMenu from '../../src/svelte/components/ExportMenu.svelte';

  const props: ComponentProps<typeof ExportMenu> = $props();
  provideI18n('en', 'content');
</script>

<ExportMenu {...props} />
