<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;
use Talea\Core\Domains;
use Talea\Core\MigrationSupport;
use Talea\Core\SiteUrl;

/**
 * Preserves existing centralized sign-in hosts when upgrading to the rule that only site 1's primary domain
 * (is_primary = TRUE) or preview address (kind = 'preview') serves centralized sign-in: if site 1 has no verified
 * primary domain row yet, promotes its oldest already-verified domain row (the host primaryLoginHost() previously
 * returned) to is_primary = TRUE so existing installations keep their sign-in host and passkeys.
 */
final class PromoteVerifiedSiteOneLoginHost extends AbstractMigration
{
    public function up(): void
    {
        $adapter = $this->getAdapter();
        if (MigrationSupport::ownerTableInSiteRun($adapter, 'site_domains') || !$this->hasTable('site_domains')) {
            return;
        }
        $prefix = (string) $adapter->getOption('table_prefix');
        $isFirstOwner = $prefix === MigrationSupport::installPrefix($adapter);
        $table = $prefix . 'site_domains';
        $lockedHost = $isFirstOwner ? SiteUrl::hostOf(SiteUrl::fromEnvironment()) : '';

        $rows = $this->getSelectBuilder()
            ->select(['domain_id', 'host', 'is_primary', 'verified_at'])
            ->from($table)
            ->where(['site_id' => 1, 'kind' => 'domain'])
            ->orderByAsc('domain_id')
            ->execute()
            ->fetchAll('assoc') ?: [];

        $candidateId = null;
        foreach ($rows as $row) {
            $host = (string) ($row['host'] ?? '');
            $isVerified = ($row['verified_at'] ?? null) !== null || ($isFirstOwner && Domains::envVerified($host));
            $isPrimary = !empty($row['is_primary']);
            if ($isPrimary && ($isVerified || ($lockedHost !== '' && $host === $lockedHost))) {
                return;
            }
            if ($isVerified && $candidateId === null) {
                $candidateId = (int) $row['domain_id'];
            }
        }
        if ($candidateId === null) {
            return;
        }

        $this->getUpdateBuilder()
            ->update($table)
            ->set(['is_primary' => false], ['is_primary' => 'boolean'])
            ->where(['site_id' => 1])
            ->execute();
        $this->getUpdateBuilder()
            ->update($table)
            ->set(['is_primary' => true, 'redirect_to_primary' => false], ['is_primary' => 'boolean', 'redirect_to_primary' => 'boolean'])
            ->where(['domain_id' => $candidateId, 'site_id' => 1])
            ->execute();
    }

    public function down(): void
    {
    }
}
