<?php

namespace App\Http\Controllers\Admin;

use App\Exports\CustomerFollowUpExport;
use App\Http\Requests\CustomerFollowUpListRequest;
use App\Http\Requests\CustomerFollowUpNoteRequest;
use App\Http\Resources\CustomerFollowUpNoteResource;
use App\Http\Resources\CustomerFollowUpResource;
use App\Models\User;
use App\Services\CustomerFollowUpService;
use Exception;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Maatwebsite\Excel\Facades\Excel;

class CustomerFollowUpController extends AdminController implements HasMiddleware
{
    private CustomerFollowUpService $service;

    public function __construct(CustomerFollowUpService $service)
    {
        parent::__construct();
        $this->service = $service;
    }

    public static function middleware(): array
    {
        return [
            new Middleware('permission:customers'),
        ];
    }

    public function index(CustomerFollowUpListRequest $request)
    {
        try {
            $perPage = (int) ($request->per_page ?: 10);

            return CustomerFollowUpResource::collection(
                $this->service->list($request->group, $request->search, $perPage, $request->sort ?: null)
            );
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function summary()
    {
        try {
            return response(['data' => $this->service->summary()]);
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function export(CustomerFollowUpListRequest $request)
    {
        try {
            return Excel::download(new CustomerFollowUpExport($this->service, $request), 'Customer-Follow-up.xlsx');
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function notes(User $customer)
    {
        try {
            return CustomerFollowUpNoteResource::collection($this->service->notes($customer));
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function storeNote(CustomerFollowUpNoteRequest $request, User $customer)
    {
        try {
            $note = $this->service->addNote($customer, $request->user(), (int) $request->channel, (string) $request->note);

            return (new CustomerFollowUpNoteResource($note->load('author')))->response()->setStatusCode(201);
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }
}
