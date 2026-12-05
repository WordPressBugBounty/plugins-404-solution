INSERT INTO {wp_abj404_spelling_cache} (url, matchdata, match_scope) VALUES 
	(%s,%s,%s)
  ON DUPLICATE KEY UPDATE matchdata = %s
