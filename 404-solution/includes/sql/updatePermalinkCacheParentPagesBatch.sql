/* One batch of the permalink cache's parent-page pass. Every page in the key range that has a cached parent takes that
   parent's URL as a prefix and the parent's own parent as its parent, one level per pass; a page whose parent is not in
   the cache (a draft, say) is left as it is. Four values are bound: the range's lower and upper key, each twice. */
update {wp_abj404_permalink_cache} updateme

inner join (
    select main.id as id_to_update,
           replace(concat(parent.url, main.url), '//', '/') as new_url,
           parent.post_parent as new_post_parent

    from {wp_abj404_permalink_cache} main

    inner join {wp_abj404_permalink_cache} parent
    on main.post_parent = parent.id

    /* only include pages that have a parent. */
    where main.post_parent != 0
    and main.id > %d and main.id <= %d
) newdata

on updateme.id = newdata.id_to_update

set updateme.url = newdata.new_url,
 updateme.post_parent = newdata.new_post_parent

where updateme.post_parent != 0
and updateme.id > %d and updateme.id <= %d
