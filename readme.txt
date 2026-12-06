WP Request Profiler 0.3.0

Install:
1. Upload the ZIP via Plugins > Add New > Upload Plugin.
2. Activate.
3. Open Tools > Request Profiler.
4. Generate/rotate the token.
5. While logged in as an administrator, append ?wprp=TOKEN to the URL you want to profile.
   If the URL already has a query string, append &wprp=TOKEN.
6. Load the page once. Open Tools > Request Profiler and inspect the saved report.

Security:
- Only logged-in users with manage_options and the correct token can trigger a profile.
- Reports are stored in wp-content/uploads/wp-request-profiler.
- Reports can contain SQL values and server file paths. Delete them after diagnosis.
- Do not use the profiling URL for public traffic or share it.

Limitations:
- SQL timing uses SAVEQUERIES and begins when this normal plugin is loaded. It cannot capture queries that ran earlier in bootstrap.
- Hook timing is aggregate per hook, not per individual callback.
- Included files are listed; reliable per-file include execution time is not exposed by PHP without deeper instrumentation.
- Profiling adds overhead. Compare multiple runs and never treat profiled timings as production baseline.

0.2.0 adds sequential request phases and limits hook timing to selected diagnostic hooks. Hook durations include nested work.

Changes in 0.3.0:
- Reports rank measured PHP callback self time by component and show callback names, hooks, and source files.
- Callback timing covers selected hooks and can miss callbacks added after a hook starts. Reference-sensitive callbacks are skipped.
- Browser capture shows resource file names, matching WordPress handles, request durations, and navigation metrics. Collection requires a completed browser load and an authenticated AJAX request.
- Browser resource timing describes network loading. It does not measure JavaScript execution or stylesheet processing. Resource requests can overlap.
- Browser data expires after seven days. Download JSON after the browser data appears to retain it.
- WordPress asset owner labels are inferred from the emitted URL. Bundles, rewritten URLs, and third-party assets can be unattributed.
