<?php

namespace App\Http\Controllers;

use App\Http\Requests\CatalogListRequest;
use App\Http\Requests\UsuarioRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Traits\ApiResponser;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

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

        if (!$usuario) {
            return response()->json([
                'status' => 'error',
                'message' => 'Usuario no encontrado'
            ], 404); // Not Found
        }

        return response()->json([
            'status' => 'success',
            'data' => new  UserResource($usuario)
        ], 200); // OK
    }

    public function store(UsuarioRequest $request)
    {
        $data = $request->validated();

        try {
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => Hash::make($data['password']),
                'role' => $data['role'],
            ]);
        } catch (QueryException $exception) {
            return $this->userWriteError($exception);
        }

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

        try {
            $usuario->save();
        } catch (QueryException $exception) {
            return $this->userWriteError($exception);
        }

        return response()->json([
            'message' => 'Usuario actualizado correctamente.',
            'data' => $usuario,
        ], 200);
    }

    /** Las excepciones de escritura pueden contener el hash en los parámetros SQL. */
    private function userWriteError(QueryException $exception): JsonResponse
    {
        Log::error('Error de base de datos al guardar un usuario.', ['code' => $exception->getCode()]);

        return response()->json(['message' => 'No se pudo guardar el usuario.'], 500);
    }


    public function destroy($id){
        // Buscar la usuario antes de eliminarla
        $usuario = User::find($id);

        // Verificar si la usuario existe
        if (!$usuario) {
            return response()->json([
                'status' => 'error',
                'message' => 'Parcela no encontrada.'
            ], 404); // 404 Not Found
        }

        // Eliminar usuario
        $usuario->delete();

        // Retornar la respuesta con la usuario eliminada
        return response()->json([
            'status' => 'success',
            'data' => $usuario
        ], 200); // 200 OK
    }
}
