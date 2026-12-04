/**
 * Runs a lazily loaded feature, logging a failed import or setup instead of rejecting unhandled.
 */
export default function loadOptional(load: () => Promise<{ default: () => void }>): void {
  load()
    .then(({ default: init }) => {
      init();
      m.redraw();
    })
    .catch((error) => {
      console.error('[fof-pwa] Failed to load an optional feature:', error);
    });
}
