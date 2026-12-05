/* Frozen contract for the release already loaded in memory while the plugin
   updates itself: plugins 4.3.6 to 4.4.2 read this file when an export runs,
   send the text to the database as it is (no value bound, no placeholder
   filled) and stream the rows, so it must stay a statement those releases can
   run. The current release does not read it (getRedirectsExportPage.sql reads
   the export in keyset pages). Delete with 4.4.2 update support.
   See tests/PreviousReleaseSqlTemplateContractTest.php. */

/* UNBOUNDED-OK: streamed row-at-a-time via mysqli_fetch in RedirectsBulkReader::redirectsExportRows; never accumulated into a PHP array */
SELECT r.url as from_url,
	   CASE
       		when r.status = 1 then 'Manual'
       		when r.status = 2 then 'Auto'
       		when r.status = 3 then 'Captured'
       		when r.status = 4 then 'Ignored'
       		when r.status = 5 then 'Later'
       		when r.status = 6 then 'Regex'
            else 'unknown'
       end as status,
       CASE
       		when r.type = 0 then '404'
       		when r.type = 1 then 'Page/Post'
       		when r.type = 2 then 'Category'
       		when r.type = 3 then 'Tag'
       		when r.type = 4 then 'External'
       		when r.type = 5 then 'Homepage'
            else 'dunno'
       end as type,
       CASE
       		when pc.url is not null then pc.url
            when r.final_dest = '0' then null
            else r.final_dest
       end as to_url,
       wpp.post_type as type_wp,
       COALESCE(r.engine, '') as engine,
       r.code,
       r.query_mode,
       /* read by RedirectExportDestination::csvColumns() to resolve a post,
          category or tag destination to the URL the live redirect uses */
       r.type as type_id,
       r.final_dest,
       pc.url as cached_url

from {wp_abj404_redirects} r

/* final_dest is a wp_posts.ID only for a post redirect (type 1); for a category
   or tag redirect it is a term id, and the same number names an unrelated post. */
left outer join {wp_abj404_permalink_cache} pc
on r.final_dest = pc.id and r.type = 1

left outer join {wp_posts} wpp
on r.final_dest = wpp.ID and r.type = 1


where r.url is not null and r.url != ''

