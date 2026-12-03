<?php

namespace App\Http\Requests\Admin;

use App\Models\Announcement;
use App\Support\Admin\PublicationListing;
use Illuminate\Foundation\Http\FormRequest;

class ListAnnouncementsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    public function rules(): array
    {
        return PublicationListing::rules(Announcement::AUDIENCES);
    }
}
