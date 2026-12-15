<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListNoticesRequest;
use App\Http\Requests\Admin\PublicationActionRequest;
use App\Http\Requests\Admin\StoreNoticeRequest;
use App\Http\Requests\Admin\UpdateNoticeRequest;
use App\Http\Resources\Admin\NoticeResource;
use App\Models\Notice;
use App\Services\Admin\NoticeAdministration;
use App\Support\Admin\Listing;
use App\Support\Admin\PublicationListing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NoticeController extends Controller
{
    private const WITH = ['student:id,name,full_name,email', 'course:id,title', 'author:id,name'];

    public function __construct(private readonly NoticeAdministration $notices) {}

    public function index(ListNoticesRequest $request): JsonResponse
    {
        $query = Notice::query()->with(self::WITH);

        if ($request->filled('category')) {
            $query->where('notices.category', $request->query('category'));
        }
        if ($request->filled('student_id')) {
            $query->where('notices.user_id', (int) $request->query('student_id'));
        }
        PublicationListing::apply($query, $request, ['title', 'body']);

        return response()->json(Listing::respond($query->paginate(Listing::perPage($request)), NoticeResource::class));
    }

    public function store(StoreNoticeRequest $request): JsonResponse
    {
        $notice = $this->notices->create($request->user(), $request->validated());

        return (new NoticeResource($notice->load(self::WITH)))->response()->setStatusCode(201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return (new NoticeResource(Notice::query()->with(self::WITH)->findOrFail($id)))->response();
    }

    public function update(UpdateNoticeRequest $request, string $id): JsonResponse
    {
        return (new NoticeResource($this->notices->update($request->user(), $id, $request->validated())->load(self::WITH)))->response();
    }

    public function publish(PublicationActionRequest $request, string $id): JsonResponse
    {
        return (new NoticeResource($this->notices->publish($request->user(), $id, $request->validated('reason'))->load(self::WITH)))->response();
    }

    public function unpublish(PublicationActionRequest $request, string $id): JsonResponse
    {
        return (new NoticeResource($this->notices->unpublish($request->user(), $id, $request->validated('reason'))->load(self::WITH)))->response();
    }

    /** The matter is dealt with. The student keeps it as history until it is archived. */
    public function resolve(PublicationActionRequest $request, string $id): JsonResponse
    {
        return (new NoticeResource($this->notices->resolve($request->user(), $id, $request->validated('reason'))->load(self::WITH)))->response();
    }

    public function archive(PublicationActionRequest $request, string $id): JsonResponse
    {
        return (new NoticeResource($this->notices->archive($request->user(), $id, $request->validated('reason'))->load(self::WITH)))->response();
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $this->notices->delete($request->user(), $id);

        return response()->json(['message' => 'Notice deleted.']);
    }
}
