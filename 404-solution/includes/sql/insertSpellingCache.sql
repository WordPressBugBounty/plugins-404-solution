/* Frozen contract for the release already loaded in memory while the plugin
   updates itself: plugin 4.3.6 reads this file when it stores a spelling
   match, binds url, match data and the update clause, and runs the result, so
   it must stay a statement that release can run. The current release does not
   read it (insertSpellingCacheForScope.sql stores the match scope too).
   See tests/PreviousReleaseSqlTemplateContractTest.php. */


INSERT INTO {wp_abj404_spelling_cache} (url, matchdata) VALUES 
	(%s,%s)
  ON DUPLICATE KEY UPDATE matchdata = %s
