<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
use App\Exceptions\ExceptionFactory;
use App\Http\Middleware\SendIntegrationEvents;
use App\Http\Permissions\Permission;
use App\Http\Permissions\PermissionDescribe;
use App\Http\Permissions\PermissionMiddleware;
use App\Http\Resources\AttributeResource;
use App\Http\Resources\DictionaryResource;
use App\Http\Resources\FacilityResource;
use App\Models\Attribute;
use App\Models\Dictionary;
use App\Models\Facility;
use App\Models\LogEntry;
use App\Services\Database\DatabaseDumpHelper;
use App\Services\System\LogService;
use App\Services\System\TranslationsService;
use App\Tquery\Tables\AttributeTquery;
use App\Tquery\Tables\DictionaryTquery;
use App\Tquery\Tables\PositionTquery;
use App\Utils\AppVersion;
use App\Utils\Date\DateHelper;
use App\Utils\Nullable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;
use Throwable;

/** System endpoints without authorization */
class SystemController extends ApiController
{
    protected function initPermissions(): void
    {
        $this->permissionOneOf(Permission::loggedIn)->except(
            'translationList',
            'facilityIcon',
            'dictionaryList',
            'attributeList',
            'status',
        );
    }

    #[OA\Get(
        path: '/api/v1/system/translation/{lang}/list',
        description: new PermissionDescribe(Permission::any),
        summary: 'All translations',
        tags: ['System'],
        parameters: [
            new OA\Parameter(
                name: 'lang',
                in: 'path',
                required: true,
                schema: new OA\Schema(schema: 'string'),
                example: 'pl-pl',
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'OK'),
        ]
    )]
    public function translationList(string $locale, TranslationsService $service): JsonResponse
    {
        return new JsonResponse($service->translationList($locale));
    }

    #[OA\Get(
        path: '/api/v1/system/facility/list',
        description: new PermissionDescribe([Permission::loggedIn]),
        summary: 'All facilities',
        tags: ['System'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'OK',
                content: new OA\JsonContent(properties: [
                    new OA\Property(
                        property: 'data',
                        type: 'array',
                        items: new OA\Items(ref: '#/components/schemas/FacilityResource'),
                    ),
                ]),
            ),
        ]
    )]
    public function facilityList(): JsonResource
    {
        return FacilityResource::collection(Facility::query()->get());
    }

    #[OA\Get(
        path: '/api/v1/system/facility/{facility}/icon',
        description: new PermissionDescribe(Permission::any),
        summary: 'Facility icon',
        tags: ['System'],
        parameters: [
            new OA\Parameter(
                name: 'facility',
                description: 'Facility id',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'string', format: 'uuid', example: 'UUID'),
            ),
            new OA\Parameter(
                name: 'h',
                description: 'Hash of the icon, makes the response cacheable',
                in: 'query',
                schema: new OA\Schema(type: 'string'),
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'OK', content: new OA\MediaType(mediaType: 'image/svg+xml')),
            new OA\Response(response: 404, description: 'Not Found'),
        ]
    )] /** @throws ApiException */
    public function facilityIcon(Facility $facility, Request $request): Response
    {
        if ($facility->icon_svg === null) {
            ExceptionFactory::notFound()->throw();
        }
        return new Response($facility->icon_svg, headers: [
            'Content-Type' => 'image/svg+xml',
            // The image is admin-provided, and it must not act as a document of this origin when
            // opened directly.
            'Content-Security-Policy' => "sandbox; default-src 'none'; style-src 'unsafe-inline'",
            'X-Content-Type-Options' => 'nosniff',
            // The URL with the hash of the icon always gives that icon. Any other URL gives the
            // current icon, which may change.
            'Cache-Control' => ($request->query('h') === $facility->iconHash())
                ? 'private, max-age=31536000, immutable' : 'private, no-cache',
        ]);
    }

    #[OA\Get(
        path: '/api/v1/system/dictionary/list',
        description: new PermissionDescribe(Permission::any),
        summary: 'All dictionaries',
        tags: ['System'],
        parameters: [new OA\Parameter(name: 'in', in: 'query')],
        responses: [
            new OA\Response(
                response: 200,
                description: 'OK',
                content: new OA\JsonContent(properties: [
                    new OA\Property(
                        property: 'data',
                        type: 'array',
                        items: new OA\Items(
                            ref: '#/components/schemas/DictionaryResource',
                        ),
                    ),
                ]),
            ),
        ]
    )]
    public function dictionaryList(): JsonResource
    {
        $dictionariesQuery = Dictionary::query();
        $this->applyRequestIn($dictionariesQuery);
        return DictionaryResource::collection(
            $dictionariesQuery->with(['positions', 'values', 'positions.values'])->get(),
        );
    }

    #[OA\Get(
        path: '/api/v1/system/attribute/list',
        description: new PermissionDescribe(Permission::any),
        summary: 'All attributes',
        tags: ['System'],
        parameters: [new OA\Parameter(name: 'in', in: 'query')],
        responses: [
            new OA\Response(
                response: 200,
                description: 'OK',
                content: new OA\JsonContent(properties: [
                    new OA\Property(
                        property: 'data',
                        type: 'array',
                        items: new OA\Items(
                            ref: '#/components/schemas/AttributeResource',
                        ),
                    ),
                ]),
            ),
        ]
    )]
    public function attributeList(): JsonResource
    {
        $attributesQuery = Attribute::query()->orderBy('default_order');
        $this->applyRequestIn($attributesQuery);
        return AttributeResource::collection($attributesQuery->get());
    }

    // logged in - no openapi
    public function attributeTqueryGet(AttributeTquery $tquery): JsonResponse
    {
        return new JsonResponse($tquery->getConfigArray());
    }

    // logged in - no openapi
    public function attributeTqueryPost(AttributeTquery $tquery, Request $request): JsonResponse
    {
        return new JsonResponse($tquery->query($request));
    }

    // logged in - no openapi
    public function dictionaryTqueryGet(DictionaryTquery $tquery): JsonResponse
    {
        return new JsonResponse($tquery->getConfigArray());
    }

    // logged in - no openapi
    public function dictionaryTqueryPost(DictionaryTquery $tquery, Request $request): JsonResponse
    {
        return new JsonResponse($tquery->query($request));
    }

    // logged in - no openapi
    public function positionTqueryGet(PositionTquery $tquery): JsonResponse
    {
        return new JsonResponse($tquery->getConfigArray());
    }

    // logged in - no openapi
    public function positionTqueryPost(PositionTquery $tquery, Request $request): JsonResponse
    {
        return new JsonResponse($tquery->query($request));
    }


    #[OA\Get(
        path: '/api/v1/system/status',
        description: new PermissionDescribe(Permission::any),
        summary: 'System status',
        tags: ['System'],
        responses: [
            new OA\Response(response: 200, description: 'OK', content: new OA\JsonContent(properties: [
                new OA\Property(property: 'data', type: 'object', properties: [
                    new OA\Property(
                        property: 'version',
                        description: '"1.2.3", "1.2.3 RC4", or "dev" for a build without a release tag',
                        type: 'string',
                        example: '1.2.3',
                    ),
                    new OA\Property(property: 'appEnv', type: 'string', example: 'production'),
                    new OA\Property(property: 'appEnvColor', type: 'string', example: '#AABBCC', nullable: true),
                    new OA\Property(property: 'appEnvFgColor', type: 'string', example: '#FFFFFF', nullable: true),
                    new OA\Property(property: 'randomUuid', type: 'string', format: 'uuid', example: 'UUID'),
                    new OA\Property(property: 'currentDate', type: 'datetime'),
                    new OA\Property(
                        property: 'userTimezone',
                        description: 'Region/City',
                        type: 'string',
                        example: 'Europe/Warsaw',
                    ),
                    new OA\Property(property: 'commitHash', type: 'string', nullable: true),
                    new OA\Property(property: 'commitDate', type: 'datetime', nullable: true),
                    new OA\Property(property: 'dumpsEnabled', type: 'bool', example: true),
                    new OA\Property(property: 'lastDump', type: 'datetime', nullable: true),
                    new OA\Property(property: 'cpu15m', type: 'float', nullable: true),
                    new OA\Property(property: 'freeDiskSpaceMb', type: 'float', nullable: true),
                    new OA\Property(
                        property: 'integrationEvents',
                        description: 'Present only when integration events are initialized.',
                        type: 'object',
                        properties: [
                            new OA\Property(
                                property: 'last',
                                type: 'object',
                                nullable: true,
                                properties: [
                                    new OA\Property(property: 'seq', type: 'integer'),
                                    new OA\Property(property: 'createdAt', type: 'datetime'),
                                ],
                            ),
                            new OA\Property(
                                property: 'listeners',
                                type: 'array',
                                items: new OA\Items(properties: [
                                    new OA\Property(property: 'listenerCode', type: 'string'),
                                    new OA\Property(
                                        property: 'lastProcessedEventSeq',
                                        type: 'integer',
                                        nullable: true,
                                    ),
                                    new OA\Property(property: 'createdAt', type: 'datetime'),
                                    new OA\Property(property: 'updatedAt', type: 'datetime'),
                                ]),
                            ),
                        ],
                    ),
                ]),
            ])),
        ]
    )]
    public function status(): JsonResponse
    {
        $cache = Cache::get('system_status');
        if (is_array($cache) && count($cache) === 5) {
            [$commitHash, $commitDateZulu, $cpu15m, $freeDiskSpaceMb, $lastDump] = $cache;
        } else {
            try {
                [$commitHash, $commitDate] = file(
                    App::storagePath('app/git-version.txt'),
                    FILE_IGNORE_NEW_LINES,
                );
                $commitDateZulu = DateHelper::toZuluString(
                    DateTimeImmutable::createFromFormat('Y-m-d H:i:s P', $commitDate)
                        ->setTimezone(new DateTimeZone('UTC')),
                );
                ob_start();
                system('uptime');
                $cpu15m = Str::match('/[.0-9]+$/', trim(ob_get_clean() ?? ''));
                $cpu15m = strlen($cpu15m) ? floatval($cpu15m) : null;
                $freeDiskSpace = disk_free_space(App::basePath());
                $freeDiskSpaceMb = ($freeDiskSpace === false) ? null
                    : min(1999.99, round($freeDiskSpace / (2 ** 20), 2));
                $lastDump = Nullable::call(DatabaseDumpHelper::lastDumpDatetime(), DateHelper::toZuluString(...));
            } catch (Throwable) {
                [$commitHash, $commitDateZulu, $cpu15m, $freeDiskSpaceMb, $lastDump] = [null, null, null, null, null];
            }
            Cache::put(
                'system_status',
                [$commitHash, $commitDateZulu, $cpu15m, $freeDiskSpaceMb, $lastDump],
                15 /* 15s */,
            );
        }
        return new JsonResponse([
            'data' => [
                'version' => AppVersion::get(),
                'appEnv' => Config::string('app.env'),
                'appEnvColor' => Config::get('app.env_color') ?: null,
                'appEnvFgColor' => Config::get('app.env_fg_color') ?: null,
                'randomUuid' => Str::uuid()->toString(),
                'currentDate' => DateHelper::toZuluString(new DateTimeImmutable()),
                'userTimezone' => DateHelper::getUserTimezone()->getName(),
                'commitHash' => $commitHash,
                'commitDate' => $commitDateZulu,
                'dumpsEnabled' => DatabaseDumpHelper::dumpsEnabled(),
                'lastDump' => $lastDump,
                'cpu15m' => $cpu15m,
                'freeDiskSpaceMb' => $freeDiskSpaceMb,
                ...$this->eventsDbStatus(),
            ],
        ]);
    }

    private function eventsDbStatus(): array
    {
        if (!SendIntegrationEvents::isInitialized() || !PermissionMiddleware::permissions()->developer) {
            return [];
        }
        $integrationEventsDb = DB::connection('integration_events');
        $lastEvent = $integrationEventsDb->table('events_out')
            ->orderByDesc('seq')->first(['seq', 'created_at']);

        return [
            'integrationEvents' => [
                'last' => $lastEvent ? [
                    'seq' => $lastEvent->seq,
                    'createdAt' => DateHelper::dbToZuluString($lastEvent->created_at),
                ] : null,
                'listeners' => $integrationEventsDb->table('listeners')
                    ->get(['listener_code', 'last_processed_event_seq', 'created_at', 'updated_at'])
                    ->map(fn(object $listener): array => [
                        'listenerCode' => $listener->listener_code,
                        'lastProcessedEventSeq' => $listener->last_processed_event_seq,
                        'createdAt' => DateHelper::dbToZuluString($listener->created_at),
                        'updatedAt' => DateHelper::dbToZuluString($listener->updated_at),
                    ]),
            ],
        ];
    }

    #[OA\Post(
        path: '/api/v1/system/log',
        description: new PermissionDescribe([Permission::loggedIn]),
        summary: 'Add log entry',
        requestBody: new OA\RequestBody(
            content: new OA\JsonContent(
                required: ['source', 'logLevel'],
                properties: [
                    new OA\Property(property: 'source', type: 'string', example: 'api_fe_js_error'),
                    new OA\Property(property: 'logLevel', type: 'string', enum: LogEntry::LEVELS, example: 'info'),
                    new OA\Property(property: 'message', type: 'string', example: 'message', nullable: true),
                    new OA\Property(property: 'context', type: 'string', example: null, nullable: true),
                ],
            ),
        ),
        tags: ['System'],
        responses: [
            new OA\Response(response: 201, description: 'Created', content: new OA\JsonContent(properties: [
                new OA\Property(property: 'data', properties: [
                    new OA\Property(property: 'id', type: 'string', format: 'uuid', example: 'UUID'),
                ]),
            ])),
            new OA\Response(response: 400, description: 'Bad Request'),
            new OA\Response(response: 401, description: 'Unauthorised'),
        ],
    )]
    /** @throws Throwable */
    public function log(
        LogService $logService,
        Request $request,
    ): JsonResponse {
        $data = $this->validate(LogEntry::getInsertValidator(['source', 'log_level', 'message', 'context']));
        $logEntryIsd = $logService->addEntry(
            request: $request,
            source: $data['source'],
            logLevel: $data['log_level'],
            message: $data['message'] ?? null,
            context: $data['context'] ?? null,
        );
        return $this->createdIdResponse($logEntryIsd);
    }
}
