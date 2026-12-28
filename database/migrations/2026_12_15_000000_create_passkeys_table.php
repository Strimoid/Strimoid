<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreatePasskeysTable extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('passkeys', function (Blueprint $table) {
            $table->increments('id');

            $table->integer('authenticatable_id')->unsigned()->index();
            $table->foreign('authenticatable_id')
                ->references('id')->on('users')
                ->onDelete('cascade');

            $table->string('name');
            $table->text('credential_id')->unique();
            $table->json('data');

            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::drop('passkeys');
    }
}
