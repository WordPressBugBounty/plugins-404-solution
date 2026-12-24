<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/RedirectInsertStatement.php';

/** Persists an admitted redirect under the caller's graph ownership predicate. */
final class ABJ404_Solution_RedirectSourcePersistence {
    private ABJ404_Solution_DatabaseCore $core;
    private ABJ404_Solution_RedirectLookupRepository $lookup;
    private ABJ404_Solution_RedirectWriteAdmissionPolicy $admission;
    private ABJ404_Solution_StatusCountsMutationSync $counts;

    public function __construct(ABJ404_Solution_DatabaseCore $core, ABJ404_Solution_Functions $functions,
                                 ABJ404_Solution_RedirectWriteAdmissionPolicy $admission,
                                 ABJ404_Solution_StatusCountsMutationSync $counts) {
        $this->core = $core;
        $this->lookup = new ABJ404_Solution_RedirectLookupRepository($core, $functions);
        $this->admission = $admission;
        $this->counts = $counts;
    }

    /**
     * Return the ID the statement wrote. Trash takes no graph lock, so the owner can leave the live set before the
     * promotion runs. In that case, admit the row once more, as if the trash had landed first.
     *
     * @param array{table:string,sourceUrl:string,timestamp:int,canonicalUrl:string,liveColumns:ABJ404_Solution_RedirectsLiveColumnSet,
     *   sourceConflictScope:'any'|'manual'|'none',ownershipPredicate:string,importSourceSpellings?:list<string>} $target
     * @return array{id:int,existingId:int,before:array<int,array{status:int,disabled:int,count:int}>|null,error:string,reason?:'source-owned'}
     */
    public function store(ABJ404_Solution_RedirectSpec $spec, array $target): array {
        $empty = array('id' => 0, 'existingId' => 0, 'before' => null);
        $import = isset($target['importSourceSpellings']);
        if ($import && !method_exists(ABJ404_Solution_RedirectInsertStatement::class, 'executeImport')) { // @phpstan-ignore function.alreadyNarrowedType (released update window)
            return $empty + array('error' => ''); // Let the import use its ordered lookup.
        }
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $owner = $this->sourceOwner($spec, $target['sourceUrl'], $target['sourceConflictScope'] === 'any', $import);
            if ($owner['error'] !== '') {
                $refused = $empty + array('error' => $owner['error']);
                return isset($owner['reason']) ? $refused + array('reason' => $owner['reason']) : $refused;
            }
            $before = $owner['id'] > 0 ? $this->counts->snapshot('id = %d', array($owner['id'])) : null;
            $context = $target + array('existingId' => $owner['id']);
            if ($context['liveColumns']->has('query_order_key')) {
                // A promotion with no new query policy keeps the owner's stored policy.
                $key = ABJ404_Solution_RedirectQueryKeyStore::keyForWrite($this->core, $target['sourceUrl'],
                    (int)$spec->getStatus(), $spec->getQueryMode() ?? ($owner['promotedQueryMode'] ?? null));
                if ($key['last_error'] !== '') { return $empty + array('error' => $import ? '' : $key['last_error']); }
                $context['queryOrderKey'] = $key['key'];
            }
            $statement = ABJ404_Solution_RedirectInsertStatement::fromSpec($spec, $context);
            if ($import) {
                $receipt = $statement->executeImport($this->core, $target['ownershipPredicate']);
                return is_int($receipt) ? array('id' => $receipt, 'existingId' => 0, 'before' => null, 'error' => '')
                    : $empty + array('error' => $receipt);
            }
            try {
                $result = $statement->execute($this->core);
            } catch (ABJ404_Solution_DatabaseMutationFailedException $e) {
                // Ordinary evidence and redirects report a refused write as unsaved so a visitor can still redirect.
                return $empty + array('error' => ABJ404_Solution_MutationFailure::databaseError($e));
            }
            if (isset($result['last_error']) && is_string($result['last_error']) && $result['last_error'] !== '') {
                return $empty + array('error' => $result['last_error']);
            }
            $id = $statement->storedId($result);
            if ($id > 0 || $owner['id'] === 0) {
                return array('id' => $id, 'existingId' => $owner['id'], 'before' => $before, 'error' => '');
            }
        }
        return $empty + array('error' => 'The row owning this source URL changed during promotion; nothing was saved: '
            . $target['sourceUrl']);
    }

    /** @return array{id:int,error:string,reason?:'source-owned',promotedQueryMode?:string|null} */
    private function sourceOwner(ABJ404_Solution_RedirectSpec $spec, string $source, bool $mustBeAbsent, bool $import): array {
        if ($import || $spec->getDisabled() !== 0) {
            return array('id' => 0, 'error' => '');
        }
        // A capture asks whether the page already has a row, including its slash twin. Other writes ask who owns
        // the exact source so they can either promote one evidence row or report a conflict.
        $live = $mustBeAbsent && method_exists($this->lookup, 'getLiveRowsForPage') // @phpstan-ignore function.alreadyNarrowedType (released update window)
            ? $this->lookup->getLiveRowsForPage($source)
            : $this->lookup->getLiveRowsForNormalizedUrl($source);
        return $live['last_error'] !== '' ? array('id' => 0, 'error' => $live['last_error'])
            : $this->admission->sourceOwner($spec, $live['rows'], array('source' => $source, 'mustBeAbsent' => $mustBeAbsent));
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RedirectSourcePersistence::class);
}
