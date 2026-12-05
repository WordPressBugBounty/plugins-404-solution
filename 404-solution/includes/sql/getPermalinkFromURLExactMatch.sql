/* Frozen contract for the release already loaded in memory while the plugin
   updates itself: plugin 4.4.2 reads this file after the new release replaced
   its directory, fills the url markers and the byte-exact comparison markers
   below, expands the table names and constants, and runs the result, so it must
   stay a statement that release can run. The current release reads
   getPermalinkFromURLSamePage.sql instead: that file asks for the same page in
   any letter case, which needs marker words 4.4.2 never fills.
   See tests/PreviousReleaseSqlTemplateContractTest.php. */

/* UNBOUNDED-OK: bounded keyset: WHERE url IN (2 url variants); returns at most a handful of redirect rows */
select r.*
from {wp_abj404_redirects} r

left outer join {wp_posts} p
on r.final_dest = p.id

left outer join {wp_terms} t
on r.final_dest = t.term_id

where   r.url in ('{url1}', '{url2}')
        /* the IN list above is the sargable index lookup (it matches ignoring collation);
           this keeps only byte-exact matches, whatever the connection charset. */
        and ({url1_is_exact} or {url2_is_exact})
        /* a disabled value of '1' means in the trash. */
        and r.disabled = 0 
        and r.status in ({ABJ404_STATUS_MANUAL}, {ABJ404_STATUS_AUTO})
        and r.type not in ({ABJ404_TYPE_404_DISPLAYED})

        /* only include the redirect if the page exists, the destination is external,
           the type is homepage (final_dest is always 0 for TYPE_HOME),
           or the redirect code needs no destination (410 Gone, 451 Unavailable).
           final_dest is a post id for a post redirect and a term id for a
           category or tag redirect; the id spaces overlap, so each type is
           checked against its own table. */
        and ((p.id is not null and r.type = {ABJ404_TYPE_POST})
             or (t.term_id is not null and r.type in ({ABJ404_TYPE_CAT}, {ABJ404_TYPE_TAG}))
             or r.type = {ABJ404_TYPE_EXTERNAL}
             or r.type = {ABJ404_TYPE_HOME}
             or r.code in (410, 451))
        and (p.post_status in ('publish', 'published') or r.type != 1)

        /* scheduled redirect: only match within active date range */
        and (r.start_ts IS NULL OR r.start_ts <= UNIX_TIMESTAMP())
        and (r.end_ts IS NULL OR r.end_ts > UNIX_TIMESTAMP())

-- make sure the first url appears first.
order by (CASE
			when {url1_is_exact} then 1
			when {url2_is_exact} then 2
			else 'Unknown'
         end),
         r.timestamp desc
