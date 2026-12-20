<?php

// *****************************************************************************
// ** A job controller stands where the workflows meet,
// ** Guiding each task with a steady, silemt beat/
// ** It queues up the future, releases the past,
// ** A conductor of code, making moments last. -Dan
// *****************************************************************************

namespace App\Http\Controllers;

use App\Http\Resources\AvailableJobResource;
use App\Models\ContractorProfile;
use App\Models\Job;
use App\Models\JobActivity;
use App\Models\JobImage;
use App\Models\JobMessage;
use App\Models\Property;
use App\Models\User;
use App\Services\LifecycleNotificationService;
use App\Services\PaymentAgreementService;
use App\Services\AppointmentService;
use App\Models\JobAppointment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class JobController extends Controller
{
    public function __construct(
        private readonly LifecycleNotificationService $notifications
    ) {}

    private function logJobEvent(Job $job, ?User $user, string $type, string $description): void
    {
        JobActivity::create([
            'job_id' => $job->id,
            'user_id' => $user ? $user->id : null,
            'activity_type' => $type,
            'description' => $description,
        ]);

        JobMessage::create([
            'job_id' => $job->id,
            'sender_user_id' => null,
            'message' => $description,
            'message_type' => 'system',
        ]);
    }

    public function availableJobs(Request $request)
    {
        $user = Auth::guard('api')->user();

        if (! $user) {
            return response()->json(['error' => 'Unauthenticated'], 401);
        }

        $approvedContractor = ContractorProfile::where('user_id', $user->id)
            ->where('status', 'approved')
            ->exists();

        if (! $approvedContractor && ! $user->hasRole('admin')) {
            return response()->json(['error' => 'Approved contractor access is required'], 403);
        }

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:100'],
            'budget' => ['nullable', 'string', 'in:any,under_100,100_250,250_500,500_plus'],
            'sort' => ['nullable', 'string', 'in:newest,oldest,highest_budget,lowest_budget'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $query = Job::with([
            'property:id,city,state',
            'estimate:id,job_id,estimate_low,estimate_high',
        ])
            ->withCount('images')
            ->whereNull('handyman_id')
            ->whereIn('status', ['posted', 'requested']);

        if (! empty($validated['search'])) {
            $search = $validated['search'];

            $query->where(function ($query) use ($search) {
                $query->where('initial_description', 'like', '%'.$search.'%')
                    ->orWhere('skills', 'like', '%'.$search.'%')
                    ->orWhereHas('property', function ($propertyQuery) use ($search) {
                        $propertyQuery->where(function ($locationQuery) use ($search) {
                            $locationQuery->where('city', 'like', '%'.$search.'%')
                                ->orWhere('state', 'like', '%'.$search.'%');
                        });
                    });
            });
        }

        if (! empty($validated['category'])) {
            $category = $validated['category'];

            $query->where('skills', 'like', '%'.$category.'%');
        }

        switch ($validated['budget'] ?? 'any') {
            case 'under_100':
                $query->whereNotNull('agreed_price')
                    ->where('agreed_price', '<', 100);
                break;

            case '100_250':
                $query->whereBetween('agreed_price', [100, 250]);
                break;

            case '250_500':
                $query->whereBetween('agreed_price', [250, 500]);
                break;

            case '500_plus':
                $query->where('agreed_price', '>=', 500);
                break;
        }

        switch ($validated['sort'] ?? 'newest') {
            case 'oldest':
                $query->oldest();
                break;

            case 'highest_budget':
                $query->orderByRaw('agreed_price IS NULL ASC')
                    ->orderByDesc('agreed_price');
                break;

            case 'lowest_budget':
                $query->orderByRaw('agreed_price IS NULL ASC')
                    ->orderBy('agreed_price');
                break;

            case 'newest':
            default:
                $query->latest();
                break;
        }

        $jobs = $query->paginate($validated['per_page'] ?? 20);
        $jobs->setCollection(
            $jobs->getCollection()->map(
                fn (Job $job) => (new AvailableJobResource($job))->resolve($request)
            )
        );

        return response()->json($jobs);
    }

    public function myJobs()
    {
        $user = Auth::guard('api')->user();

        $query = Job::with(['customer', 'handyman', 'property', 'changeOrders', 'disputes', 'images', 'messages', 'activities', 'estimate']);

        $canViewCustomerJobs = $user->hasAnyRole(['customer', 'company', 'admin']);
        $canViewContractorJobs = $user->hasAnyRole(['handyman', 'company', 'admin']);

        if ($canViewCustomerJobs && $canViewContractorJobs) {
            $query->where(function ($jobQuery) use ($user) {
                $jobQuery->where('customer_id', $user->id)
                    ->orWhere('handyman_id', $user->id);
            });
        } elseif ($canViewContractorJobs) {
            $query->where('handyman_id', $user->id);
        } else {
            $query->where('customer_id', $user->id);
        }

        return response()->json($query->latest()->get());
    }

    public function show($id)
    {
        $user = Auth::guard('api')->user();

        $job = Job::findOrFail($id);

        $isCustomer = $job->customer_id == $user->id;
        $isAssignedHandyman = $job->handyman_id == $user->id;
        $isAvailableForHandyman = $user->hasAnyRole(['handyman', 'company'])
            && ! $job->handyman_id
            && in_array($job->status, ['posted', 'requested'], true)
            && ContractorProfile::where('user_id', $user->id)
                ->where('status', 'approved')
                ->exists();
        $isAdmin = $user->hasRole('admin');

        if (! $isCustomer && ! $isAssignedHandyman && ! $isAvailableForHandyman && ! $isAdmin) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        if ($isAvailableForHandyman && ! $isCustomer && ! $isAssignedHandyman && ! $isAdmin) {
            $job->load([
                'property:id,city,state',
                'estimate:id,job_id,estimate_low,estimate_high',
            ])->loadCount('images');

            return response()->json(
                (new AvailableJobResource($job))->resolve(request())
            );
        }

        $job->load([
            'customer',
            'handyman',
            'property',
            'changeOrders',
            'disputes',
            'reports',
            'images',
            'messages.sender',
            'activities.user',
            'estimate',
        ]);

        return response()->json($job);
    }

    private function getAccessibleProperty($propertyId)
    {
        if (! $propertyId) {
            return null;
        }

        $user = Auth::guard('api')->user();

        return Property::where('id', $propertyId)
            ->where(function ($query) use ($user) {
                $query->where('owner_user_id', $user->id)
                    ->orWhereHas('users', function ($query) use ($user) {
                        $query->where('users.id', $user->id);
                    });
            })
            ->firstOrFail();
    }

    private function formatPropertyAddress(Property $property)
    {
        $line1 = trim($property->street_address ?? '');
        $line2 = trim($property->address_line_2 ?? '');
        $apartment = trim($property->apartment ?? '');

        $cityStateZip = trim(
            trim($property->city ?? '').', '.
            trim($property->state ?? '').' '.
            trim($property->zip ?? '')
        );

        $parts = array_filter([
            $line1,
            $line2,
            $apartment ? 'Apt/Unit '.$apartment : '',
            $cityStateZip,
        ]);

        return implode(', ', $parts);
    }

    // Customer posts a job
    public function postJob(Request $request)
    {
        $user = Auth::guard('api')->user();

        if (! $user) {
            return response()->json(['error' => 'Unauthenticated'], 401);
        }

        $validated = $request->validate([
            'property_id' => ['nullable', 'integer'],
            'address' => ['nullable', 'string', 'max:500'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
            'initial_description' => ['required', 'string', 'max:5000'],
            'agreed_price' => ['nullable', 'numeric', 'min:0', 'max:999999.99'],
            'onsite_contact_name' => ['nullable', 'string', 'max:255'],
            'onsite_contact_phone' => ['nullable', 'string', 'max:50'],
            'skills' => ['nullable', 'array'],
            'images' => ['nullable', 'array', 'max:10'],
            'images.*' => ['image', 'mimes:jpg,jpeg,png,webp,gif', 'max:5120'],
        ]);

        $property = $this->getAccessibleProperty($validated['property_id'] ?? null);

        $address = $property
            ? $this->formatPropertyAddress($property)
            : trim($validated['address'] ?? '');

        if ($address === '') {
            return response()->json([
                'message' => 'An address or property_id is required.',
            ], 422);
        }

        $createData = [
            'customer_id' => $user->id,
            'status' => 'posted',
            'address' => $address,
            'lat' => $validated['lat'] ?? 0,
            'lng' => $validated['lng'] ?? 0,
            'initial_description' => $validated['initial_description'],
            'agreed_price' => $validated['agreed_price'] ?? null,
            'onsite_contact_name' => $validated['onsite_contact_name'] ?? null,
            'onsite_contact_phone' => $validated['onsite_contact_phone'] ?? null,
            'skills' => $validated['skills'] ?? [],
        ];

        if ($property && Schema::hasColumn('jobs', 'property_id')) {
            $createData['property_id'] = $property->id;
        }

        $job = Job::create($createData);

        if ($request->hasFile('images')) {
            foreach ($request->file('images') as $image) {
                $path = $image->store('jobs/'.$job->id, 'private');
                JobImage::create([
                    'job_id' => $job->id,
                    'image_path' => $path,
                ]);
            }
        }

        $this->logJobEvent($job, $user, 'job_posted', 'Job was posted by '.$user->name.'.');

        return response()->json($job->load(['images', 'property', 'messages', 'activities']), 201);
    }

    public function uploadImages(Request $request, $id)
    {
        $job = Job::findOrFail($id);

        $user = Auth::guard('api')->user();

        if (! $user) {
            return response()->json(['error' => 'Unauthenticated'], 401);
        }

        if ($job->customer_id != $user->id && $job->handyman_id != $user->id) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $request->validate([
            'images' => ['required', 'array', 'min:1', 'max:10'],
            'images.*' => ['required', 'image', 'mimes:jpg,jpeg,png,webp,gif', 'max:5120'],
        ]);

        if ($job->images()->count() + count($request->file('images')) > 20) {
            return response()->json([
                'message' => 'A job may have no more than 20 images.',
            ], 422);
        }

        foreach ($request->file('images') as $image) {
            $path = $image->store('jobs/'.$job->id, 'private');

            JobImage::create([
                'job_id' => $job->id,
                'image_path' => $path,
            ]);
        }

        $job->refresh();

        return response()->json([
            'success' => true,
            'images' => $job->images()->get(),
            'message' => 'Images uploaded successfully',
            'job' => $job->load('images'),
        ]);
    }

    public function deleteImage($jobId, $imageId)
    {
        $user = Auth::guard('api')->user();

        // Find job and ensure ownership/permission
        $job = Job::findOrFail($jobId);

        // SECURITY CHECK (adjust to your logic)
        if (! $user || $job->customer_id != $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 403);
        }

        // Find image belonging to this job
        $image = JobImage::where('id', $imageId)
            ->where('job_id', $jobId)
            ->first();

        if (! $image) {
            return response()->json([
                'success' => false,
                'message' => 'Image not found',
            ], 404);
        }

        Storage::disk('private')->delete($image->image_path);
        Storage::disk('public')->delete($image->image_path);

        // Delete DB record
        $image->delete();

        return response()->json([
            'success' => true,
        ]);
    }

    // Nearby handymen, simple radius filter
    public function nearbyHandymen(Request $request)
    {
        $validated = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'radius' => ['nullable', 'numeric', 'min:1', 'max:100'],
        ]);

        $lat = $validated['lat'];
        $lng = $validated['lng'];
        $radius = $validated['radius'] ?? 10;

        $handymen = User::withRole('handyman')
            ->selectRaw(
                '*, (3959 * acos(cos(radians(?)) * cos(radians(lat)) * cos(radians(lng) - radians(?)) + sin(radians(?)) * sin(radians(lat)))) AS distance',
                [$lat, $lng, $lat]
            )
            ->having('distance', '<=', $radius)
            ->get();

        return response()->json($handymen);
    }

    // Handyman accepts job
    public function acceptJob($id)
    {
        $user = Auth::guard('api')->user();

        if (! $user) {
            return response()->json(['error' => 'Unauthenticated'], 401);
        }

        $approvedContractor = ContractorProfile::where('user_id', $user->id)
            ->where('status', 'approved')
            ->exists();

        if (! $approvedContractor) {
            return response()->json(['error' => 'Approved contractor access is required'], 403);
        }

        $updated = DB::transaction(function () use ($id, $user) {
            $job = Job::where('id', $id)
                ->whereNull('handyman_id')
                ->whereIn('status', ['posted', 'requested'])
                ->lockForUpdate()
                ->first();

            if (! $job) {
                return null;
            }

            abort_if((int) $job->customer_id === (int) $user->id, 409,
                'You cannot accept your own job as its contractor.');
            $job->handyman_id = $user->id;
            $job->status = 'accepted';
            $job->save();

            $this->logJobEvent($job, $user, 'job_accepted', $user->name.' accepted this job.');

            return $job->load(['customer', 'handyman', 'property', 'images', 'messages', 'activities']);
        });

        if (! $updated) {
            return response()->json([
                'error' => 'Job is no longer available',
            ], 409);
        }

        $this->notifications->jobStatusChanged(
            $updated,
            'accepted',
            $user
        );

        return response()->json($updated);
    }

    public function startJob($id)
    {
        $user = Auth::guard('api')->user();

        $job = DB::transaction(function () use ($id, $user) {
            $job = Job::query()->lockForUpdate()->findOrFail($id);

            if ($job->handyman_id != $user->id) {
                return response()->json(['error' => 'Forbidden'], 403);
            }

            if ($job->status != 'accepted') {
                return response()->json(['error' => 'Job must be accepted before it can start'], 409);
            }

            app(PaymentAgreementService::class)->assertJobStatusChangeAllowed((int) $job->id, 'in_progress');
            app(AppointmentService::class)->start($job, $user);

            $job->update([
                'status' => 'in_progress',
            ]);

            $this->logJobEvent($job, $user, 'job_started', $user->name.' started this job.');

            return $job;
        }, 3);
        if (! ($job instanceof Job)) {
            return $job;
        }

        $this->notifications->jobStatusChanged($job, 'in_progress', $user);

        return response()->json($job->load(['messages', 'activities']));
    }

    public function completeJob($id)
    {
        $user = Auth::guard('api')->user();

        $job = DB::transaction(function () use ($id, $user) {
            $job = Job::query()->lockForUpdate()->findOrFail($id);

            if ($job->handyman_id != $user->id) {
                return response()->json(['error' => 'Forbidden'], 403);
            }

            if ($job->status != 'in_progress') {
                return response()->json(['error' => 'Job must be in progress before completion'], 409);
            }

            app(PaymentAgreementService::class)->assertJobStatusChangeAllowed((int) $job->id, 'completed');
            app(AppointmentService::class)->close($job, $user, 'completed');

            $job->update([
                'status' => 'completed',
            ]);

            $estimate = $job->estimate()->lockForUpdate()->first();
            if (
                $estimate
                && $estimate->actual_hours !== null
                && $estimate->actual_material_cost !== null
                && $estimate->final_invoice !== null
            ) {
                $estimate->update([
                    'status' => 'completed',
                    'completed_at' => now(),
                ]);
            }

            $this->logJobEvent($job, $user, 'job_completed', $user->name.' marked this job complete.');

            return $job;
        }, 3);
        if (! ($job instanceof Job)) {
            return $job;
        }

        $this->notifications->jobStatusChanged($job, 'completed', $user);

        return response()->json($job->load(['messages', 'activities']));
    }

    public function cancelJob($id)
    {
        $user = Auth::guard('api')->user();

        $job = DB::transaction(function () use ($id, $user) {
            $job = Job::query()->lockForUpdate()->findOrFail($id);

            if ($job->customer_id != $user->id) {
                return response()->json(['error' => 'Forbidden'], 403);
            }

            if (in_array($job->status, ['completed', 'cancelled'], true)) {
                return response()->json(['error' => 'Job cannot be cancelled'], 409);
            }

            app(PaymentAgreementService::class)->assertJobStatusChangeAllowed((int) $job->id, 'cancelled');
            app(AppointmentService::class)->close($job, $user, 'cancelled');

            $job->update([
                'status' => 'cancelled',
            ]);

            $this->logJobEvent($job, $user, 'job_cancelled', $user->name.' cancelled this job.');

            return $job;
        }, 3);
        if (! ($job instanceof Job)) {
            return $job;
        }

        $this->notifications->jobStatusChanged($job, 'cancelled', $user);

        return response()->json($job->load(['messages', 'activities']));
    }

    public function updateStatus(Request $request, $id)
    {
        $user = Auth::guard('api')->user();

        $job = DB::transaction(function () use ($request, $id, $user) {
            $job = Job::query()->lockForUpdate()->findOrFail($id);

            $validated = $request->validate([
                'status' => [
                    'required',
                    Rule::in([
                        'posted',
                        'requested',
                        'accepted',
                        'in_progress',
                        'change_requested',
                        'completed',
                        'cancelled',
                    ]),
                ],
            ]);

            $isAdmin = $user->hasRole('admin');
            $isCustomer = $job->customer_id == $user->id;
            $isContractor = $job->handyman_id == $user->id;

            if (! $isAdmin && ! $isCustomer && ! $isContractor) {
                return response()->json(['message' => 'Unauthorized'], 403);
            }

            $transitions = [
                'posted' => ['requested', 'cancelled'],
                'requested' => ['accepted', 'cancelled'],
                'accepted' => ['in_progress', 'change_requested', 'cancelled'],
                'in_progress' => ['completed', 'change_requested', 'cancelled'],
                'change_requested' => ['accepted', 'in_progress', 'cancelled'],
                'completed' => [],
                'cancelled' => [],
            ];
            $newStatus = $validated['status'];

            if (! in_array($newStatus, $transitions[$job->status] ?? [], true)) {
                return response()->json([
                    'message' => 'That job status transition is not allowed.',
                ], 409);
            }

            if (
                ! $isAdmin
                && $isCustomer
                && ! in_array($newStatus, ['change_requested', 'cancelled'], true)
            ) {
                return response()->json([
                    'message' => 'Customers can request a change or cancel an active job.',
                ], 403);
            }

            if (
                ! $isAdmin
                && $isContractor
                && ! in_array(
                    $newStatus,
                    ['accepted', 'in_progress', 'change_requested', 'completed'],
                    true
                )
            ) {
                return response()->json([
                    'message' => 'Contractors cannot apply that job status.',
                ], 403);
            }

            app(PaymentAgreementService::class)->assertJobStatusChangeAllowed((int) $job->id, $newStatus);

            $previousStatus = $job->status;
            if ($newStatus === 'in_progress' && $previousStatus === 'accepted' && $isContractor) {
                app(AppointmentService::class)->start($job, $user);
            } elseif (in_array($newStatus, ['completed', 'cancelled'], true)) {
                app(AppointmentService::class)->close($job, $user, $newStatus);
            }
            $job->update(['status' => $newStatus]);

            $description = $user->name
                .' changed the job status from '
                .str_replace('_', ' ', $previousStatus)
                .' to '
                .str_replace('_', ' ', $newStatus)
                .'.';
            $this->logJobEvent(
                $job,
                $user,
                'job_status_changed',
                $description
            );

            return $job;
        }, 3);
        if (! ($job instanceof Job)) {
            return $job;
        }

        $this->notifications->jobStatusChanged($job, $job->status, $user);

        return response()->json($job->load(['messages', 'activities']));
    }

    public function update(Request $request, $id)
    {
        $user = Auth::guard('api')->user();

        if (! $user) {
            return response()->json(['error' => 'Unauthenticated'], 401);
        }

        $job = Job::findOrFail($id);

        if ($job->customer_id != $user->id) {

            return response()->json([
                'message' => 'Unauthorized',
            ], 403);
        }

        $validated = $request->validate([
            'property_id' => ['nullable', 'integer'],
            'address' => ['nullable', 'string', 'max:500'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
            'initial_description' => ['required', 'string', 'max:5000'],
            'agreed_price' => ['nullable', 'numeric', 'min:0', 'max:999999.99'],
            'onsite_contact_name' => ['nullable', 'string', 'max:255'],
            'onsite_contact_phone' => ['nullable', 'string', 'max:50'],
            'skills' => ['nullable', 'array'],
            'images' => ['nullable', 'array', 'max:10'],
            'images.*' => ['image', 'mimes:jpg,jpeg,png,webp,gif', 'max:5120'],
        ]);

        if (
            $request->hasFile('images')
            && $job->images()->count() + count($request->file('images')) > 20
        ) {
            return response()->json([
                'message' => 'A job may have no more than 20 images.',
            ], 422);
        }

        $property = $this->getAccessibleProperty($validated['property_id'] ?? null);

        $address = $property
            ? $this->formatPropertyAddress($property)
            : trim($validated['address'] ?? '');

        if ($address === '') {
            return response()->json([
                'message' => 'An address or property_id is required.',
            ], 422);
        }

        $updateData = [
            'address' => $address,
            'lat' => $validated['lat'] ?? 0,
            'lng' => $validated['lng'] ?? 0,
            'initial_description' => $validated['initial_description'],
            'agreed_price' => $validated['agreed_price'] ?? null,
            'onsite_contact_name' => $validated['onsite_contact_name'] ?? null,
            'onsite_contact_phone' => $validated['onsite_contact_phone'] ?? null,
            'skills' => $validated['skills'] ?? [],
        ];

        if (Schema::hasColumn('jobs', 'property_id')) {
            $updateData['property_id'] = $property ? $property->id : null;
        }

        $job = DB::transaction(function () use ($id, $user, $updateData) {
            $lockedJob = Job::query()->lockForUpdate()->findOrFail($id);
            if ($lockedJob->customer_id != $user->id) {
                return null;
            }

            $lockedJob->fill($updateData);
            if ($lockedJob->isDirty(PaymentAgreementService::RESERVED_JOB_FIELDS)) {
                app(PaymentAgreementService::class)->assertJobTermsEditable((int) $lockedJob->id);
            }
            $lockedJob->save();

            return $lockedJob;
        }, 3);
        if (! $job) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        if ($request->hasFile('images')) {
            foreach ($request->file('images') as $image) {
                $path = $image->store('jobs/'.$job->id, 'private');

                JobImage::create([
                    'job_id' => $job->id,
                    'image_path' => $path,
                ]);
            }
        }

        return response()->json($job->load(['images', 'property']));
    }

    public function destroy($id)
    {
        $user = Auth::guard('api')->user();

        return DB::transaction(function () use ($id, $user) {
            $job = Job::query()->lockForUpdate()->findOrFail($id);

            if (! $user->hasRole('admin') && $job->customer_id != $user->id) {

                return response()->json([
                    'message' => 'Unauthorized',
                ], 403);
            }

            $agreement = DB::table('payment_agreements')->where('job_id', $job->id)->lockForUpdate()->first(['id']);
            $payment = DB::table('payments')->where('job_id', $job->id)->lockForUpdate()->first(['id']);
            abort_if($agreement !== null || $payment !== null, 409, 'Jobs with payment history cannot be deleted.');

            abort_if(JobAppointment::where('job_id', $job->id)->exists(), 409, 'Jobs with visit history cannot be deleted.');
            $job->delete();

            return response()->json([
                'success' => true,
                'message' => 'Job deleted successfully',
            ]);
        }, 3);
    }
}
