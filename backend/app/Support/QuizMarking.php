<?php

namespace App\Support;

use App\Models\QuizAttempt;
use App\Models\QuizAttemptAnswer;
use App\Models\QuizQuestion;
use Carbon\CarbonInterface;

/**
 * Marks the questions the system can mark when an attempt ends (#58). Every question of the quiz
 * ends up with an answer row, so what is still waiting for an instructor (#73) is exactly the
 * manual answers with no `marked_at`.
 *
 * - Choice questions (multiple choice, multiple response, true/false) are all or nothing: the
 *   chosen options must be exactly the correct ones.
 * - A short answer with accepted answers matches any of them after trimming and collapsing spaces,
 *   ignoring case unless the question is case sensitive.
 * - A manual question the student left empty scores 0 at once, since there is nothing to read. A
 *   manual question with an answer waits for an instructor.
 */
final class QuizMarking
{
    /**
     * @return array{auto_score: float, pending_manual: bool}
     */
    public static function mark(QuizAttempt $attempt, CarbonInterface $now): array
    {
        $questions = $attempt->quiz->questions()->with('options')->get();
        $answers = $attempt->answers()->get()->keyBy('question_id');
        $autoScore = 0.0;
        $pending = false;

        foreach ($questions as $question) {
            $answer = $answers->get($question->id) ?? new QuizAttemptAnswer([
                'attempt_id' => (string) $attempt->id,
                'question_id' => (string) $question->id,
                'saved_at' => $now,
            ]);

            if ($question->marking === QuizQuestion::MARKING_AUTO) {
                $correct = self::isCorrect($question, $answer);
                $answer->is_correct = $correct;
                $answer->marks_awarded = $correct ? $question->marks : 0;
                $answer->marked_at = $now;
                $autoScore += $correct ? (float) $question->marks : 0.0;
            } elseif (self::isBlank($answer)) {
                $answer->is_correct = false;
                $answer->marks_awarded = 0;
                $answer->marked_at = $now;
            } else {
                $pending = true;
            }

            $answer->save();
        }

        return ['auto_score' => round($autoScore, 2), 'pending_manual' => $pending];
    }

    private static function isCorrect(QuizQuestion $question, QuizAttemptAnswer $answer): bool
    {
        if ($question->type === QuizQuestion::TYPE_SHORT_ANSWER) {
            $given = self::normalise((string) $answer->answer_text, (bool) ($question->settings['case_sensitive'] ?? false));
            if ($given === '') {
                return false;
            }
            foreach ($question->settings['accepted_answers'] ?? [] as $accepted) {
                if (self::normalise((string) $accepted, (bool) ($question->settings['case_sensitive'] ?? false)) === $given) {
                    return true;
                }
            }

            return false;
        }

        $chosen = collect($answer->selected_option_ids ?? [])->map(fn ($id) => (string) $id)->unique()->sort()->values()->all();
        $correct = $question->options->where('is_correct', true)->pluck('id')->map(fn ($id) => (string) $id)->sort()->values()->all();

        return $chosen !== [] && $chosen === $correct;
    }

    private static function isBlank(QuizAttemptAnswer $answer): bool
    {
        return trim((string) $answer->answer_text) === '' && ($answer->selected_option_ids ?? []) === [];
    }

    private static function normalise(string $text, bool $caseSensitive): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return $caseSensitive ? $text : mb_strtolower($text);
    }
}
