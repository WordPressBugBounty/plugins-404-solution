SELECT duplicate.id AS duplicate_id, kept.id AS kept_id
FROM {wp_abj404_lookup} duplicate
INNER JOIN {wp_abj404_lookup} kept
    ON kept.lkup_value = duplicate.lkup_value AND kept.id < duplicate.id
LEFT JOIN {wp_abj404_lookup} older
    ON older.lkup_value = kept.lkup_value AND older.id < kept.id
WHERE older.id IS NULL
    AND EXISTS (SELECT 1 FROM {wp_abj404_logsv2} logs WHERE logs.username = duplicate.id)
ORDER BY duplicate.id
LIMIT %d
