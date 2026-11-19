/* Frozen contract for the release already loaded in memory while the plugin
   updates itself: plugin 4.3.6 reads this file after the new release replaced
   its directory, fills only the log id, order, offset and page-size markers
   below, and runs the result, so it must stay a statement that release can run.
   The current release reads getLogRecordsFromSource.sql instead.
   See tests/PreviousReleaseSqlTemplateContractTest.php. */


select {wp_abj404_logsv2}.id as log_id,
       {wp_abj404_logsv2}.timestamp,
       {wp_abj404_logsv2}.user_ip as remote_host,
       {wp_abj404_logsv2}.referrer,
       {wp_abj404_logsv2}.dest_url as action,
       {wp_abj404_logsv2}.requested_url as url,
       COALESCE({wp_abj404_logsv2}.requested_url_detail, '') AS url_detail,
       usernameLookup.lkup_value as username,
       COALESCE({wp_abj404_logsv2}.engine, '') AS engine,
       {wp_abj404_logsv2}.pipeline_trace as pipeline_trace

from {wp_abj404_logsv2}

     left outer join {wp_abj404_lookup} usernameLookup
     on {wp_abj404_logsv2}.username = usernameLookup.id

where 1

/* {logsid_included}
    and {wp_abj404_logsv2}.requested_url = (select innerid.requested_url from {wp_abj404_logsv2} innerid 
                                            where innerid.id = {logsid} )
/* */

order by {orderby} {order}, 
         {wp_abj404_logsv2}.timestamp desc
limit {start}, {perpage}
