<?php

namespace App\Http\Controllers;

use App\Http\Permissions\Permission;
use App\Http\Permissions\PermissionMiddleware;
use App\Models\Facility;
use App\Models\User;
use App\Rules\Valid;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Routing\ControllerMiddlewareOptions;
use Illuminate\Support\Facades\Validator;
use OpenApi\Attributes as OA;

#[OA\Info(version: ApiController::VERSION, title: 'Memo API')]
abstract class ApiController extends Controller
{
    /**
     * The minor version developed on this branch, also the version of the API. The version of a build comes from
     * its release tag (see AppVersion), and scripts/build_release.php checks that the tag matches this one.
     */
    final public const string VERSION = '0.23.x';

    public function __construct()
    {
        $this->permissionOneOf(Permission::any);
        $this->initPermissions();
    }

    /**
     * The current request, resolved lazily. The controller instance is cached on the route and may
     * outlive a single request (e.g. consecutive in-process test requests), so the request must not
     * be captured in the constructor.
     */
    protected function request(): Request
    {
        return request();
    }

    protected function validate(array $rules): array
    {
        Valid::reset();
        return $this->request()->validate($rules + ['dry_run' => Valid::bool(['declined'], sometimes: true)]);
    }

    public function getFacilityOrFail(): Facility
    {
        return PermissionMiddleware::facility();
    }

    public function getUserOrFail(): User
    {
        return PermissionMiddleware::user();
    }

    protected function facilityOrNull(?string $facilityId): ?Facility
    {
        return ($facilityId === null) ? null : Facility::query()->findOrFail($facilityId);
    }

    protected function createdIdResponse(string $id): JsonResponse
    {
        return new JsonResponse(data: ['data' => ['id' => $id]], status: 201);
    }

    /** Require permission in initPermissions() */
    protected function permissionOneOf(Permission ...$permissions): ControllerMiddlewareOptions
    {
        return $this->middleware(
            PermissionMiddleware::class . ':' .
            implode(',', array_map(fn(Permission $permission) => $permission->name, $permissions))
        );
    }

    protected function getRequestIn(): array
    {
        // no use of Valid rule generator to keep this fast as possible
        $in = $this->request()->validate(['in' => 'nullable|string|lowercase'])['in'] ?? null;
        if ($in) {
            $inArr = explode(',', $in);
            Validator::validate(['in' => $inArr], ['in.*' => 'bail|required|string|uuid']);
            return array_values(array_unique($inArr));
        }
        return [];
    }

    protected function applyRequestIn(EloquentBuilder|Builder $query, string $column = 'id', bool $required = false): void
    {
        if ($required) {
            $this->request()->validate(['in' => 'required']);
        }
        if (($in = $this->getRequestIn())) {
            $query->whereIn($column, $in);
        }
    }

    abstract protected function initPermissions(): void;
}
