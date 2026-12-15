<?php

namespace App\Http\Controllers;

use App\Http\Requests\CatalogListRequest;
use App\Http\Requests\UsuarioRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Traits\ApiResponser;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class UsuarioController extends Controller
{
    use ApiResponser;

    public function index(CatalogListRequest $request)
    {
        $search = $request->validated('search');
        $sortBy = $request->validated('sort_by', 'id');
        $sortDir = $request->validated('sort_dir', 'asc');

        $query = User::query();

        if ($search !== null && $search !== '') {
            $query->where('name', 'like', "%{$search}%");
        }

        $query->orderBy($sortBy, $sortDir);

        $usuariosPaginados = $query->paginate($request->perPage(), page: $request->pageNumber());

        $usuariosResource = UserResource::collection($usuariosPaginados);

        return $this->paginatedResponse($usuariosResource, $usuariosPaginados);
    }

    public function show($id)
    {
        $usuario = User::find($id);

        if (! $usuario) {
            return $this->notFound('Usuario no encontrado');
        }

        return response()->json([
            'status' => 'success',
            'data' => new UserResource($usuario),
        ], 200); // OK
    }

    public function store(UsuarioRequest $request)
    {
        $data = $request->validated();

        $user = new User([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
            'role' => $data['role'],
        ]);
        $user->forceFill(['activo' => $data['activo'] ?? true])->saveOrFail();

        return response()->json([
            'message' => 'Usuario creado correctamente.',
            'data' => $user,
        ], 201);
    }

    public function update(UsuarioRequest $request, User $usuario)
    {
        $data = $request->validated();
        $usuario = DB::transaction(function () use ($data, $request, $usuario) {
            $admins = $this->bloquearAdministradores($request);
            $registro = User::lockForUpdate()->findOrFail($usuario->id);
            $activo = (bool) ($data['activo'] ?? $registro->activo);
            if ($data['role'] !== 'admin' || ! $activo) {
                $this->protegerCuenta($registro, $request, $admins);
            }
            $registro->fill(['name' => $data['name'], 'email' => $data['email'], 'role' => $data['role']])
                ->forceFill(['activo' => $activo]);
            if (isset($data['password'])) {
                $registro->password = Hash::make($data['password']);
            }
            $registro->saveOrFail();

            return $registro;
        }, attempts: 3);

        return response()->json([
            'message' => 'Usuario actualizado correctamente.',
            'data' => $usuario,
        ], 200);
    }

    public function destroy(Request $request, int $id)
    {
        $usuario = DB::transaction(function () use ($request, $id) {
            $admins = $this->bloquearAdministradores($request);
            $registro = User::lockForUpdate()->find($id);
            if ($registro !== null) {
                $this->protegerCuenta($registro, $request, $admins);
                $registro->deleteOrFail();
            }

            return $registro;
        }, attempts: 3);
        if (! $usuario) {
            return $this->notFound('Usuario no encontrado.');
        }

        return response()->json([
            'status' => 'success',
            'data' => $usuario,
        ], 200);
    }

    /** @return list<int> */
    private function bloquearAdministradores(Request $request): array
    {
        $ids = User::where('role', 'admin')->where('activo', true)->orderBy('id')->lockForUpdate()->pluck('id')->all();
        abort_unless(in_array($request->user('api')->id, $ids, true), 403);

        return $ids;
    }

    /** @param list<int> $admins */
    private function protegerCuenta(User $cuenta, Request $request, array $admins): void
    {
        if ($admins === [$cuenta->id]) {
            throw new HttpResponseException(response()->json([
                'code' => 'ULTIMO_ADMIN_ACTIVO', 'message' => 'Debe conservarse al menos un administrador activo.',
            ], 409));
        }
        if ($cuenta->id === $request->user('api')->id) {
            throw new HttpResponseException(response()->json([
                'code' => 'CUENTA_PROPIA_PROTEGIDA', 'message' => 'Otro administrador debe realizar el cambio de esta cuenta.',
            ], 409));
        }
    }
}
