
/* UNBOUNDED-OK: bounded keyset: WHERE url IN (2 url variants); returns at most a handful of redirect rows */
select r.*
from {wp_abj404_redirects} r

left outer join {wp_posts} p
on r.final_dest = p.id

left outer join {wp_terms} t
on r.final_dest = t.term_id

/* begin literal source */
where   r.url in ('{url1}', '{url2}')
        /* the IN list above is the sargable index lookup (it matches ignoring collation);
           this keeps the rows that name the same page: the same bytes in any letter case,
           whatever the connection charset. Accents and everything else still compare exactly. */
        and ({url1_is_same_page} or {url2_is_same_page})
/* end literal source */
        /* a disabled value of '1' means in the trash. */
        and r.disabled = 0 
        and r.status in ({ABJ404_STATUS_MANUAL}, {ABJ404_STATUS_AUTO})

        /* only include the redirect if the page exists, the destination is external,
           the type is homepage (final_dest is always 0 for TYPE_HOME),
           the admin's own rule says to show the 404 page (final_dest is always 0 there too),
           or the redirect code needs no destination (410 Gone, 451 Unavailable).
           A "show the 404 page" rule is an answer, so it is found like any other rule and nothing
           after the lookup can override it. Only the admin's own (manual) rule counts: a captured
           or ignored 404 is stored with the same type, and its status is not in the list above.
           final_dest is a post id for a post redirect and a term id for a
           category or tag redirect; the id spaces overlap, so each type is
           checked against its own table. */
        and ((p.id is not null and r.type = {ABJ404_TYPE_POST})
             or (t.term_id is not null and r.type in ({ABJ404_TYPE_CAT}, {ABJ404_TYPE_TAG}))
             or r.type = {ABJ404_TYPE_EXTERNAL}
             or r.type = {ABJ404_TYPE_HOME}
             or (r.type = {ABJ404_TYPE_404_DISPLAYED} and r.status = {ABJ404_STATUS_MANUAL})
             or r.code in ({terminal_codes}))
        and (p.post_status in ('publish', 'published') or r.type != 1)

        /* scheduled redirect: only match within active date range */
        and (r.start_ts IS NULL OR r.start_ts <= UNIX_TIMESTAMP())
        and (r.end_ts IS NULL OR r.end_ts > UNIX_TIMESTAMP())

/* literal rank */
-- make sure the first url appears first, then its trailing-slash twin, then a row that
-- differs from them only in letter case (a source saved before capitals stopped mattering).
order by (CASE
			when {url1_is_exact} then 1
			when {url2_is_exact} then 2
			else 3
         end),
         r.timestamp desc
