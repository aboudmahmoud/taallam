<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * FULLTEXT indexes replacing the PostgreSQL GIN / tsvector search (04 §4.7, P02-T07), on the
 * `search_words` columns the application fills with ArabicNormalizer. Queries use
 * `MATCH (search_words) AGAINST (ArabicNormalizer::prefixQuery(q) IN BOOLEAN MODE)`
 * (`+w1* +w2*` = `w1:* & w2:*`); the soft-delete predicate of the GIN index moves into them.
 *
 * Built with InnoDB's stopword list off (session setting, read when an index is created), so
 * short Arabic and English words such as "will" or "على" are indexed like any other. The
 * server must also run with innodb_ft_min_token_size=1 (04 §2): a server setting, made in
 * deployment and CI, not here.
 */
return new class extends Migration
{
    /** table => index (the PostgreSQL index names) */
    private const array INDEXES = [
        'people_student' => 'student_search_idx',
        'people_guardian' => 'guardian_search_idx',
        'assessment_question' => 'question_search_idx',
        'communication_message' => 'message_search_idx',
    ];

    public function up(): void
    {
        DB::statement('set session innodb_ft_enable_stopword = off');

        try {
            foreach (self::INDEXES as $table => $index) {
                DB::statement("alter table `{$table}` add fulltext index `{$index}` (`search_words`)");
            }
        } finally {
            DB::statement('set session innodb_ft_enable_stopword = default');
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $index) {
            DB::statement("alter table `{$table}` drop index `{$index}`");
        }
    }
};
