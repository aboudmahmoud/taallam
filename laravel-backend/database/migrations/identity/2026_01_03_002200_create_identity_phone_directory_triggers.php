<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * identity.keep_phone_directory (Flyway V2200) → AFTER INSERT / AFTER UPDATE triggers on
 * identity_user_account (04 §5.3): the directory row of an account follows its phone number
 * and its deletion, also for writes that bypass the models (ETL, imports).
 * identity.phone_hash(p) = hex sha256 of the UTF-8 number = MySQL SHA2(p, 256).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            create trigger identity_user_account_phone_directory_ins after insert on identity_user_account for each row
            begin
              if new.deleted_at is null and new.phone_e164 is not null then
                insert into identity_phone_directory (phone_hash, tenant_id, user_id) values (sha2(new.phone_e164, 256), new.tenant_id, new.id);
              end if;
            end
            SQL);
        DB::unprepared(<<<'SQL'
            create trigger identity_user_account_phone_directory_upd after update on identity_user_account for each row
            begin
              if not (new.phone_e164 <=> old.phone_e164 and new.deleted_at <=> old.deleted_at) then
                delete from identity_phone_directory where tenant_id = new.tenant_id and user_id = new.id;
                if new.deleted_at is null and new.phone_e164 is not null then
                  insert into identity_phone_directory (phone_hash, tenant_id, user_id) values (sha2(new.phone_e164, 256), new.tenant_id, new.id);
                end if;
              end if;
            end
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('drop trigger if exists identity_user_account_phone_directory_ins');
        DB::unprepared('drop trigger if exists identity_user_account_phone_directory_upd');
    }
};
