<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListAnnouncementsRequest;
use App\Http\Requests\Admin\PublicationActionRequest;
use App\Http\Requests\Admin\StoreAnnouncementRequest;
use App\Http\Requests\Admin\UpdateAnnouncementRequest;
use App\Http\Resources\Admin\AnnouncementResource;
use App\Models\Announcement;
use App\Services\Admin\AnnouncementAdministration;
use App\Support\Admin\Listing;
use App\Support\Admin\PublicationListing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AnnouncementController extends Controller
{
    private const WITH = ['course:id,title', 'cohort:id,code,name', 'author:id,name'];

    public function __construct(private readonly AnnouncementAdministration $announcements) {}

    public function index(ListAnnouncementsRequest $request): JsonResponse
    {
        $query = Announcement::query()->with(self::WITH);
        PublicationListing::apply($query, $request, ['title', 'content']);

        return response()->json(Listing::respond($query->paginate(Listing::perPage($request)), AnnouncementResource::class));
    }

    public function store(StoreAnnouncementRequest $request): JsonResponse
    {
        $announcement = $this->announcements->create($request->user(), $request->validated());

        return (new AnnouncementResource($announcement->load(self::WITH)))->response()->setStatusCode(201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return (new AnnouncementResource(Announcement::query()->with(self::WITH)->findOrFail($id)))->response();
    }

    public function update(UpdateAnnouncementRequest $request, string $id): JsonResponse
    {
        return (new AnnouncementResource($this->announcements->update($request->user(), $id, $request->validated())->load(self::WITH)))->response();
    }

    public function publish(PublicationActionRequest $request, string $id): JsonResponse
    {
        return (new AnnouncementResource($this->announcements->publish($request->user(), $id, $request->validated('reason'))->load(self::WITH)))->response();
    }

    public function unpublish(PublicationActionRequest $request, string $id): JsonResponse
    {
        return (new AnnouncementResource($this->announcements->unpublish($request->user(), $id, $request->validated('reason'))->load(self::WITH)))->response();
    }

    public function archive(PublicationActionRequest $request, string $id): JsonResponse
    {
        return (new AnnouncementResource($this->announcements->archive($request->user(), $id, $request->validated('reason'))->load(self::WITH)))->response();
    }
}
