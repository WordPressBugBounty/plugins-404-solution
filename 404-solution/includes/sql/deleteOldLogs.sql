/* Frozen contract for the release already loaded in memory while the plugin
   updates itself: plugin 4.3.6 reads this file when the log table is over its
   size limit (RedirectsRetentionService), fills only the row-count marker
   below, expands the table names and runs the result, so it must stay a
   statement that release can run. The current release does not read it.
   See tests/PreviousReleaseSqlTemplateContractTest.php. */

DELETE FROM {wp_abj404_logsv2}
WHERE timestamp IS NOT NULL 
ORDER BY timestamp asc 
LIMIT {lines_to_delete};
