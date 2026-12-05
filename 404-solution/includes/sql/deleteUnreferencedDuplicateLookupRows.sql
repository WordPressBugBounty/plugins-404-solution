DELETE FROM {wp_abj404_lookup}
WHERE id IN (
    SELECT id FROM (
        SELECT duplicate.id AS id
        FROM {wp_abj404_lookup} duplicate
        WHERE EXISTS (SELECT 1 FROM {wp_abj404_lookup} kept WHERE kept.lkup_value = duplicate.lkup_value AND kept.id < duplicate.id)
            AND NOT EXISTS (SELECT 1 FROM {wp_abj404_logsv2} logs WHERE logs.username = duplicate.id)
        ORDER BY duplicate.id
        LIMIT %d
    ) AS batch
)
