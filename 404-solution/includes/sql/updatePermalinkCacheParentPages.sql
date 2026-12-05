/* Frozen contract for the release already loaded in memory while the plugin
   updates itself: plugin 4.3.6 to 4.4.2 read this file after the new release
   replaced its directory and run it as it is, so it must stay a complete
   statement with no placeholder besides the table name. The current release
   resolves parent pages in key-range batches and reads
   updatePermalinkCacheParentPagesBatch.sql instead. See
   tests/PreviousReleaseSqlTemplateContractTest.php.
   UNBOUNDED-OK: frozen statement that releases 4.3.6 to 4.4.2 run exactly as shipped
   (PreviousReleaseSqlTemplateContractTest pins its text and runs it); the current
   release never sends it, its parent-page pass is key-range statements. */

update {wp_abj404_permalink_cache} updateme

INNER JOIN (
    select main.id as id_to_update,
           /* main.url as old_url, */
           replace(concat(parent.url, main.url), '//', '/') as new_url,
           parent.post_parent as new_post_parent

    from {wp_abj404_permalink_cache} main

    left outer join {wp_abj404_permalink_cache} parent
    on main.post_parent = parent.id

    /* only include pages that have a parent. */
    where main.post_parent != 0
    order by main.id
) newdata

ON updateme.id = newdata.id_to_update

SET updateme.url = newdata.new_url,
 updateme.post_parent = newdata.new_post_parent
 
where updateme.post_parent != 0

