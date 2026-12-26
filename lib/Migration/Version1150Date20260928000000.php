<?php

namespace OCA\DuplicateFinder\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Immutable, explicit folder-batch draft revisions. No action table. */
class Version1150Date20260928000000 extends SimpleMigrationStep
{
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
    {
        $schema = $schemaClosure();
        $changed = false;
        if (!$schema->hasTable('df_folder_batches')) {
            $table = $schema->createTable('df_folder_batches');
            $table->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
            $table->addColumn('batch_id', 'string', ['length' => 32, 'notnull' => true]);
            $table->addColumn('head_revision', 'integer', ['notnull' => true]);
            $table->addColumn('created_at', 'bigint', ['notnull' => true]);
            $table->addColumn('creator', 'string', ['length' => 64, 'notnull' => true]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['batch_id'], 'df_folder_batch_identity');
            $changed = true;
        }
        if (!$schema->hasTable('df_folder_batch_revs')) {
            $table = $schema->createTable('df_folder_batch_revs');
            $table->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
            $table->addColumn('batch_id', 'string', ['length' => 32, 'notnull' => true]);
            $table->addColumn('revision', 'integer', ['notnull' => true]);
            $table->addColumn('creator', 'string', ['length' => 64, 'notnull' => true]);
            $table->addColumn('created_at', 'bigint', ['notnull' => true]);
            $table->addColumn('request_key', 'string', ['length' => 128, 'notnull' => true]);
            $table->addColumn('request_digest', 'string', ['length' => 64, 'notnull' => true]);
            $table->addColumn('record_json', 'text', ['length' => 16777215, 'notnull' => true]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['batch_id', 'revision'], 'df_folder_batch_revision');
            $table->addUniqueIndex(['creator', 'request_key'], 'df_folder_batch_retry');
            $changed = true;
        }
        return $changed ? $schema : null;
    }
}
