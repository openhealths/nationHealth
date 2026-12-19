<?php

declare(strict_types=1);

use App\Enums\Preperson\Status;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * A registration refused by eHealth used to leave the preperson without a status and an ID.
     * A record without an ID is not registered, so it becomes a draft whose registration can be continued or deleted.
     */
    public function up(): void
    {
        DB::table('prepersons')
            ->whereNull('uuid')
            ->update(['status' => Status::DRAFT->value]);
    }

    /**
     * Reverse the migrations.
     *
     * The updated records can't be told apart from other drafts, so they stay drafts.
     */
    public function down(): void {}
};
