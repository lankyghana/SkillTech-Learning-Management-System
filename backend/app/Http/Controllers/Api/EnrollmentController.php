<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EnrollmentController extends Controller
{
    /**
     * Check whether the authenticated user is enrolled in a course.
     */
    public function status(Request $request, string $courseId)
    {
        $isEnrolled = DB::table('enrollments')
            ->where('student_id', $request->user()->id)
            ->where('course_id', $courseId)
            ->exists();

        return response()->json(['isEnrolled' => $isEnrolled]);
    }

    public function studentIndex(Request $request)
    {
        $enrollments = DB::table('enrollments')
            ->join('courses', 'courses.id', '=', 'enrollments.course_id')
            ->where('enrollments.student_id', $request->user()->id)
            ->orderByDesc('enrollments.enrolled_at')
            ->get([
                'enrollments.id',
                'enrollments.course_id',
                'courses.title as course_title',
                'enrollments.enrolled_at',
                'enrollments.payment_status',
                'enrollments.amount_paid',
            ]);

        return response()->json($enrollments);
    }

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        //
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        //
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }
}
