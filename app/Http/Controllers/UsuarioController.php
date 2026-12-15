<?php

namespace App\Http\Controllers;

use App\Http\Requests\CatalogListRequest;
use App\Http\Requests\UsuarioRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Traits\ApiResponser;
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

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
            'role' => $data['role'],
        ]);

        return response()->json([
            'message' => 'Usuario creado correctamente.',
            'data' => $user,
        ], 201);
    }

    public function update(UsuarioRequest $request, User $usuario)
    {
        $data = $request->validated();
        $usuario->fill([
            'name' => $data['name'],
            'email' => $data['email'],
            'role' => $data['role'],
        ]);

        if (isset($data['password'])) {
            $usuario->password = Hash::make($data['password']);
        }

        $usuario->save();

        return response()->json([
            'message' => 'Usuario actualizado correctamente.',
            'data' => $usuario,
        ], 200);
    }

    public function destroy($id)
    {
        // Buscar la usuario antes de eliminarla
        $usuario = User::find($id);

        // Verificar si la usuario existe
        if (! $usuario) {
            return $this->notFound('Usuario no encontrado.');
        }

        // Eliminar usuario
        $usuario->delete();

        // Retornar la respuesta con la usuario eliminada
        return response()->json([
            'status' => 'success',
            'data' => $usuario,
        ], 200); // 200 OK
    }
}
