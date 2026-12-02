<?php

/**
 * 消息模板：支持同 code 多来源共存、种子模板修改留痕与 Webhook 字段模板
 *
 * - 唯一键由 (type, key) 调整为 (source, type, key)
 * - is_modified/modified_by/seed_snapshot 用于后台编辑种子模板后的留痕与恢复
 * - payload_template 用于 Webhook 结构化字段模板
 */

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return new class {

    public function up(Builder $schema): void
    {
        if (!$schema->hasTable('sys_message_template')) {
            return;
        }

        if (!$schema->hasColumn('sys_message_template', 'payload_template')) {
            $schema->table('sys_message_template', function (Blueprint $table) {
                $table->text('payload_template')->nullable()->comment('Webhook结构化字段模板JSON')->after('content_template');
            });
        }
        if (!$schema->hasColumn('sys_message_template', 'is_modified')) {
            $schema->table('sys_message_template', function (Blueprint $table) {
                $table->tinyInteger('is_modified')->default(0)->comment('种子模板是否被后台编辑过')->after('is_system');
            });
        }
        if (!$schema->hasColumn('sys_message_template', 'modified_by')) {
            $schema->table('sys_message_template', function (Blueprint $table) {
                $table->bigInteger('modified_by')->nullable()->comment('最后修改人管理员ID')->after('is_modified');
            });
        }
        if (!$schema->hasColumn('sys_message_template', 'seed_snapshot')) {
            $schema->table('sys_message_template', function (Blueprint $table) {
                $table->text('seed_snapshot')->nullable()->comment('首次修改前种子模板字段快照')->after('modified_by');
            });
        }

        if (!$schema->hasColumn('sys_message_template', 'key')) {
            return;
        }

        // 兼容历史空 key，使用 模板code_id 或 tpl_id 保证新唯一键不冲突
        $connection = $schema->getConnection();
        $connection->table('sys_message_template')
            ->whereNull('key')
            ->orWhere('key', '')
            ->orderBy('id')
            ->chunkById(200, function ($rows) use ($connection) {
                foreach ($rows as $row) {
                    $prefix = !empty($row->template_id) ? $row->template_id . '_' : 'tpl_';
                    $connection->table('sys_message_template')
                        ->where('id', $row->id)
                        ->update(['key' => $prefix . $row->id]);
                }
            });

        $schema->table('sys_message_template', function (Blueprint $table) {
            try {
                $table->dropUnique('uk_msg_template_type_key');
            } catch (\Throwable $e) {
                // 索引不存在时忽略，保证迁移幂等
            }
            try {
                $table->unique(['source', 'type', 'key'], 'uk_msg_template_source_type_key');
            } catch (\Throwable $e) {
                // 索引已存在时忽略，保证迁移幂等
            }
        });
    }

    public function down(Builder $schema): void
    {
        if (!$schema->hasTable('sys_message_template')) {
            return;
        }

        $schema->table('sys_message_template', function (Blueprint $table) {
            try {
                $table->dropUnique('uk_msg_template_source_type_key');
            } catch (\Throwable $e) {
                // 索引不存在时忽略
            }
            try {
                $table->unique(['type', 'key'], 'uk_msg_template_type_key');
            } catch (\Throwable $e) {
                // 存在跨 source 同名模板时无法恢复旧唯一键，保留数据优先
            }
        });

        $dropColumns = array_values(array_filter([
            'payload_template',
            'is_modified',
            'modified_by',
            'seed_snapshot',
        ], fn (string $column) => $schema->hasColumn('sys_message_template', $column)));
        if ($dropColumns) {
            $schema->table('sys_message_template', function (Blueprint $table) use ($dropColumns) {
                $table->dropColumn($dropColumns);
            });
        }
    }
};
