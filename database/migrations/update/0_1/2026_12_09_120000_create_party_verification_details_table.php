<?php

declare(strict_types=1);

use App\Enums\Party\VerificationDirection;
use App\Enums\Party\VerificationStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (!Schema::hasTable('party_verification_details')) {
            Schema::create('party_verification_details', static function (Blueprint $table): void {
                $table->id();
                $table->foreignId('party_id')->constrained('parties')->cascadeOnDelete();
                $table->enum('source', VerificationDirection::values())
                    ->comment('Registry the party data was verified against');
                $table->enum('verification_status', VerificationStatus::values());
                $table->string('verification_reason');
                $table->text('verification_comment')->nullable();
                $table->string('result')->nullable()->comment('DRFO verification result code');
                $table->string('status')->nullable()->comment('MVS or DMS document status code');
                $table->timestamps();

                $table->unique(['party_id', 'source']);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('party_verification_details');
    }
};
