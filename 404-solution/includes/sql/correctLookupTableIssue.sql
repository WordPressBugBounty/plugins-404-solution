/* Frozen contract for the release already loaded in memory while the plugin
   updates itself: plugin 4.3.6 to 4.4.2 read this file after the new release
   replaced its directory and run it as it is, so it must stay a complete
   statement with no placeholder besides the table name. The current release
   moves log rows off a duplicate first and reads
   repointDuplicateLookupReferences.sql and deleteUnreferencedDuplicateLookupRows.sql
   instead. See tests/PreviousReleaseSqlTemplateContractTest.php.
   UNBOUNDED-OK: frozen statement that releases 4.3.6 to 4.4.2 run exactly as shipped
   (PreviousReleaseSqlTemplateContractTest pins its text and runs it); the current
   release never sends it, its duplicate cleanup is LIMIT-bounded statements. */

delete from {wp_abj404_lookup}
where lkup_value in (
    select lkup_value from (
	    SELECT DISTINCT lkup_value
	    FROM {wp_abj404_lookup}
	    group by lkup_value
	    having count(lkup_value) > 1
    ) a
)
