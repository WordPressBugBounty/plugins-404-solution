
/* set the min_log_id for later use in the ajax logs dropdown. */

/* Frozen contract for the releases that read this file (4.4.0 to 4.4.3): their
   DatabaseUpgradeAddedColumnBackfill::runMinLogIdBatch() fills the two placeholders
   below and runs the statement, also in the request where an update replaced
   the plugin directory under them. Keep the file and its placeholders as they are.
   The current release no longer reads it: it writes with
   LogFirstRowFlag::flagFirstRowsSql(), which derives each marker when it runs (KD-846).
   This file has placeholders, so it is not the file named logsSetMinLogID.sql, which an
   in-flight update still hands to release 4.3.6. */

update {wp_abj404_logsv2}
set min_log_id = case id
{marker_cases}
else min_log_id end
where id in ({candidate_ids})
