
/* set the min_log_id for later use in the ajax logs dropdown. */

/* The id window and the per-id markers below are filled in by
   DatabaseUpgradeAddedColumnBackfill::runMinLogIdBatch(). This file has placeholders,
   so it is not the file named logsSetMinLogID.sql, which an in-flight update still
   hands to the previous release. */

update {wp_abj404_logsv2}
set min_log_id = case id
{marker_cases}
else min_log_id end
where id in ({candidate_ids})
