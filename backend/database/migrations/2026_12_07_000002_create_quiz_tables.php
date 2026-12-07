<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Safe (new tables). Quizzes (#19): configuration, questions, answer options, attempts and
 * per-question answers.
 *
 * - Availability window: quizzes.opens_at / closes_at. Time limit: duration_minutes, copied
 *   into quiz_attempts.expires_at when an attempt starts, so the server enforces it.
 * - Attempt limit: quizzes.max_attempts, with unique (quiz_id, student_id, attempt_no).
 * - Human-assessed questions: quiz_questions.marking = 'manual' (short answer, essay);
 *   'auto' questions are marked from quiz_question_options.is_correct.
 * - Marks are decimal(6,2): they are not money.
 *
 * Delete rules (DB_DESIGN.md section 11): quiz content cascades from the quiz; attempts and
 * answers are history and restrict, so a quiz anyone has attempted cannot be deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quizzes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('course_id')->constrained('courses')->restrictOnDelete();
            $table->foreignUuid('module_id')->nullable()->constrained('course_modules')->nullOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->string('title');
            $table->text('instructions')->nullable();
            $table->dateTime('opens_at')->nullable();
            $table->dateTime('closes_at')->nullable();
            $table->unsignedSmallInteger('duration_minutes')->nullable();
            $table->unsignedSmallInteger('max_attempts')->default(1);
            $table->string('attempt_scoring', 16)->default('highest');
            $table->decimal('total_marks', 6, 2)->default(0);
            $table->decimal('pass_marks', 6, 2)->nullable();
            $table->boolean('shuffle_questions')->default(false);
            $table->string('status', 16)->default('draft');
            $table->string('results_release', 16)->default('manual');
            $table->dateTime('results_released_at')->nullable();
            $table->dateTime('published_at')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->timestamps();

            $table->index(['course_id', 'status'], 'quizzes_course_status_index');
            $table->index(['status', 'closes_at'], 'quizzes_status_closes_index');
        });

        Schema::create('quiz_questions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('quiz_id')->constrained('quizzes')->cascadeOnDelete();
            $table->string('type', 32);
            $table->string('marking', 16);
            $table->text('prompt');
            $table->decimal('marks', 6, 2)->default(1);
            $table->unsignedSmallInteger('order_index')->default(0);
            $table->text('model_answer')->nullable();
            $table->json('settings')->nullable();
            $table->timestamps();

            $table->index(['quiz_id', 'order_index'], 'quiz_questions_quiz_order_index');
        });

        Schema::create('quiz_question_options', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('question_id')->constrained('quiz_questions')->cascadeOnDelete();
            $table->text('label');
            $table->boolean('is_correct')->default(false);
            $table->unsignedSmallInteger('order_index')->default(0);
            $table->timestamps();

            $table->index(['question_id', 'order_index'], 'quiz_options_question_order_index');
        });

        Schema::create('quiz_attempts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('quiz_id')->constrained('quizzes')->restrictOnDelete();
            $table->foreignId('student_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('enrollment_id')->nullable()->constrained('enrollments')->restrictOnDelete();
            $table->unsignedSmallInteger('attempt_no');
            $table->dateTime('started_at');
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('submitted_at')->nullable();
            $table->string('status', 16)->default('in_progress');
            $table->decimal('auto_score', 6, 2)->nullable();
            $table->decimal('score', 6, 2)->nullable();
            $table->timestamps();

            $table->unique(['quiz_id', 'student_id', 'attempt_no'], 'quiz_attempts_quiz_student_no_unique');
            $table->index(['student_id', 'status'], 'quiz_attempts_student_status_index');
            $table->index(['quiz_id', 'status'], 'quiz_attempts_quiz_status_index');
        });

        Schema::create('quiz_attempt_answers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('attempt_id')->constrained('quiz_attempts')->restrictOnDelete();
            $table->foreignUuid('question_id')->constrained('quiz_questions')->restrictOnDelete();
            $table->json('selected_option_ids')->nullable();
            $table->text('answer_text')->nullable();
            $table->boolean('is_correct')->nullable();
            $table->decimal('marks_awarded', 6, 2)->nullable();
            $table->text('feedback')->nullable();
            $table->foreignId('marked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('marked_at')->nullable();
            $table->dateTime('saved_at');
            $table->timestamps();

            $table->unique(['attempt_id', 'question_id'], 'quiz_answers_attempt_question_unique');
            $table->index(['question_id', 'marked_at'], 'quiz_answers_question_marked_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quiz_attempt_answers');
        Schema::dropIfExists('quiz_attempts');
        Schema::dropIfExists('quiz_question_options');
        Schema::dropIfExists('quiz_questions');
        Schema::dropIfExists('quizzes');
    }
};
