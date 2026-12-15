<?php

namespace App\Http\Controllers;

use App\Actions\RegistrarAplicacion;
use App\Http\Requests\AplicacionRequest;
use App\Http\Requests\PaginationRequest;
use App\Http\Resources\AplicacionResource;
use App\Models\Aplicacion;
use App\Traits\ApiResponser;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class AplicacionController extends Controller
{
    use ApiResponser;

    public function index(PaginationRequest $request)
    {
        $aplicacionesPaginados = Aplicacion::with($this->relacionesDeVista())->paginate($request->perPage(), page: $request->pageNumber());
        $aplicacionesResource = AplicacionResource::collection($aplicacionesPaginados);

        return $this->paginatedResponse($aplicacionesResource, $aplicacionesPaginados);
    }

    public function show($id)
    {
        $aplicacion = Aplicacion::with($this->relacionesDeVista())->find($id);

        if (! $aplicacion) {
            return $this->notFound('Aplicación no encontrada');
        }

        return response()->json(new AplicacionResource($aplicacion), 200);
    }

    public function store(AplicacionRequest $request, RegistrarAplicacion $registrar)
    {
        $data = $request->validated();

        try {
            $aplicacion = $registrar($data);
        } catch (ValidationException $exception) {
            return $request->validationResponse($exception->errors());
        }

        if ($aplicacion === null) {
            return response()->json([
                'message' => 'Debe incluir al menos una unidad de cada producto del tratamiento.',
            ], 422);
        }

        return response()->json([
            'message' => 'Aplicación registrada correctamente.',
            'aplicacion' => new AplicacionResource($aplicacion->loadMissing($this->relacionesDeVista())),
        ], 201);
    }

    /** Elimina el registro y sus vínculos sin revertir el estado de las unidades de inventario. */
    public function destroy(Aplicacion $aplicacion): Response
    {
        $aplicacion->delete();

        return response()->noContent();
    }

    public function aprobar($id)
    {
        $aplicacion = Aplicacion::findOrFail($id);
        $aplicacion->estado = 'validada';
        $aplicacion->save();

        return response()->json(['success' => true]);
    }

    public function rechazar($id)
    {
        $aplicacion = Aplicacion::findOrFail($id);
        $aplicacion->estado = 'rechazada';
        $aplicacion->save();

        return response()->json(['success' => true]);
    }

    /** Mantiene el filtrado de unidades en el Resource para conservar sus índices originales. */
    private function relacionesDeVista(): array
    {
        return [
            'user:id,name', 'tratamiento:id,descripcion', 'unidadesProducto.producto:id,nombre',
            'sectores' => fn ($query) => $query->paraRecurso(),
        ];
    }
}
