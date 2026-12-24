<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Resolves selected spell-candidate IDs to permalinks after candidate pruning.
 */
class ABJ404_Solution_SpellCandidatePermalinkLookup {

	/** @var ABJ404_Solution_ContentRepository */
	private $contentRepository;

	/** @var ABJ404_Solution_SpellURLMatcher */
	private $urlMatcher;

	/**
	 * @param ABJ404_Solution_ContentRepository $contentRepository
	 * @param ABJ404_Solution_SpellURLMatcher $urlMatcher
	 */
	public function __construct($contentRepository, $urlMatcher) {
		$this->contentRepository = $contentRepository;
		$this->urlMatcher = $urlMatcher;
	}

	/**
	 * @param array<int, mixed> $ids
	 * @param string $rowType
	 * @param array<int, string> $observedPermalinksById
	 * @return array<int|string, string>
	 */
	public function lookup(array $ids, string $rowType, array $observedPermalinksById = array()): array {
		if (empty($ids)) {
			return [];
		}
		$result = [];
		if ($rowType === 'pages' || $rowType === 'image') {
			$intIds = array_map(function($v) { return is_scalar($v) ? (int)$v : 0; }, $ids);
			$rows = $this->contentRepository->getPermalinksByIds($intIds);
			foreach ($rows as $row) {
				$row = (array)$row;
				if (isset($row['id'], $row['url']) && is_string($row['url'])) {
					$result[(int)$row['id']] = ABJ404_Solution_ServiceLocator::get('sanitizer')->normalizeUrlString($row['url']);
				}
			}
			foreach ($intIds as $id) {
				if (!isset($result[$id]) && isset($observedPermalinksById[$id])) {
					$result[$id] = ABJ404_Solution_ServiceLocator::get('sanitizer')->normalizeUrlString($observedPermalinksById[$id]);
				}
			}
			return $result;
		}

		foreach ($ids as $id) {
			$idInt = is_scalar($id) ? (int)$id : 0;
			$permalink = $this->urlMatcher->getPermalink($idInt, $rowType);
			if (is_string($permalink) && $permalink !== '') {
				$key = (is_int($id) || is_string($id)) ? $id : (string)$idInt;
				$result[$key] = $permalink;
			}
		}
		return $result;
	}
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_SpellCandidatePermalinkLookup::class);
}
