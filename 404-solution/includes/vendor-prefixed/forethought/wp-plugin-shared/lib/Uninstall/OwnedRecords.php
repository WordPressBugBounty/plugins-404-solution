<?php
/** Find and delete the posts (with their revisions) and user meta a plugin owns, checking the primary rows. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Uninstall;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\Runner;

/** @internal */
final class OwnedRecords
{
    private Runner $runner;
    private NameAliasGuard $aliases;

    public function __construct(Runner $runner)
    {
        $this->runner = $runner;
        $this->aliases = new NameAliasGuard($runner);
    }

    /** Inspect owned posts by type and configured metadata before the first durable deletion. */
    public function posts(array $posts): array
    {
        if ($posts['types'] === []) {
            return [];
        }
        $table = CheckedSql::coreTable('posts');
        $where = CheckedSql::exactInList('post_type', $posts['types']) . self::postMetaConditions($posts['meta']);
        return $this->runner->column('posts.preflight', "SELECT p.ID FROM $table p WHERE $where", CheckedSql::PRIMARY);
    }

    /** Keep per-post and revision deletes on WordPress's cache-aware path. */
    public function deletePosts(array $ids, array $posts): void
    {
        global $wpdb;
        // The statements below name the table through WordPress's own property; refuse an unsafe name before they run.
        $table = CheckedSql::coreTable('posts');
        $meta = $ids === [] ? '' : self::postMetaConditions($posts['meta']);
        foreach ($ids as $id) {
            $id = (int) $id;
            $type = $this->runner->value('posts.type.' . $id,
                $wpdb->prepare("SELECT post_type FROM `{$wpdb->posts}` WHERE ID = %d", $id), CheckedSql::PRIMARY);
            if ($type === null) {
                continue;
            }
            if (!in_array($type, $posts['types'], true)) {
                throw UninstallFailure::storageRefused(\esc_html('posts.type.' . $id));
            }
            if ($meta !== '' && $this->runner->value('posts.meta.' . $id,
                "SELECT 1 FROM $table p WHERE p.ID = $id$meta", CheckedSql::PRIMARY) === null) {
                throw UninstallFailure::storageRefused(\esc_html('posts.meta.' . $id));
            }
            $revisions = $this->runner->column('posts.revisions.' . $id,
                $wpdb->prepare("SELECT ID FROM `{$wpdb->posts}` WHERE post_parent = %d AND post_type = 'revision'", $id), CheckedSql::PRIMARY);
            // Core can proceed to the parent after a revision delete fails. Keep the parent for a retry.
            foreach ($revisions as $revision) {
                $revision = (int) $revision;
                $this->runner->call('posts.revision.' . $revision, static fn () => \wp_delete_post_revision($revision));
                $this->verifyPost($revision);
            }
            $this->runner->call('posts.' . $id, static function () use ($id) {
                \clean_post_cache($id);
                return \wp_delete_post($id, true);
            });
            $this->verifyPost($id);
        }
    }

    /** Return existing install-wide user meta keys. */
    public function userMeta(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $table = CheckedSql::coreTable('usermeta');
        return $this->runner->column('userMeta.preflight', "SELECT DISTINCT CAST(CAST(meta_key AS CHAR) AS BINARY) AS stored_name FROM $table WHERE "
            . CheckedSql::exactInList('meta_key', $keys), CheckedSql::PRIMARY);
    }

    /** Invalidate affected users' metadata caches through WordPress and check the primary rows. */
    public function deleteUserMeta(array $keys): void
    {
        foreach ($keys as $key) {
            $this->aliases->refuse([CheckedSql::coreTable('usermeta'), 'meta_key', ''], [$key], 'userMeta.' . $key);
            $this->runner->call('userMeta.' . $key, static fn () => \delete_metadata('user', 0, \wp_slash($key), '', true));
            if ($this->userMeta([$key]) !== []) {
                throw UninstallFailure::storageRefused(\esc_html('userMeta.' . $key));
            }
        }
    }

    /** Use the same exact metadata conditions for preflight and before deleting. */
    private static function postMetaConditions(array $pairs): string
    {
        if ($pairs === []) {
            return '';
        }
        $table = CheckedSql::coreTable('postmeta');
        $conditions = '';
        foreach ($pairs as $key => $value) {
            $conditions .= " AND EXISTS (SELECT 1 FROM $table m WHERE m.post_id = p.ID AND "
                . CheckedSql::exactInList('meta_key', [$key]) . ' AND ' . CheckedSql::exactInList('meta_value', [$value]) . ')';
        }
        return $conditions;
    }

    private function verifyPost(int $id): void
    {
        $posts = CheckedSql::coreTable('posts');
        $meta = CheckedSql::coreTable('postmeta');
        $row = $this->runner->row('posts.verify.' . $id, "SELECT (SELECT COUNT(*) FROM $posts WHERE ID = $id)"
            . " + (SELECT COUNT(*) FROM $meta WHERE post_id = $id) AS remaining", CheckedSql::PRIMARY);
        if (!CheckedSql::noneRemain($row)) {
            throw UninstallFailure::storageRefused(\esc_html('posts.' . $id));
        }
    }
}
