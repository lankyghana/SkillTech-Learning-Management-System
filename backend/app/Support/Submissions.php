<?php

namespace App\Support;

use App\Models\Submission;
use App\Models\User;

class Submissions
{
    /**
     * Attach signed download links to a submission's files, for a viewer already allowed to
     * see the submission.
     */
    public static function withFileLinks(Submission $submission, User $viewer): Submission
    {
        $submission->load('submissionFiles');

        foreach ($submission->submissionFiles as $file) {
            $file->setAttribute('download_url', DownloadLinks::make(
                'submission-files.download',
                ['fileId' => (string) $file->id],
                $viewer,
            ));
        }

        return $submission;
    }
}
