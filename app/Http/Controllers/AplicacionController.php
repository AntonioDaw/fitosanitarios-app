<?php

namespace App\Http\Controllers;

use App\Actions\RegistrarAplicacion;
use App\Http\Requests\AplicacionRequest;
use App\Http\Requests\PaginationRequest;
use App\Http\Resources\AplicacionResource;
use App\Models\Aplicacion;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class AplicacionController extends Controller
{
    use ApiResponser;

    public function index(PaginationRequest $request)
    {
        $aplicacionesPaginados = Aplicacion::paginate($request->perPage(), page: $request->pageNumber());
        $aplicacionesResource = AplicacionResource::collection($aplicacionesPaginados);

        return $this->paginatedResponse($aplicacionesResource, $aplicacionesPaginados);
    }

    public function show($id)
    {
        $aplicacion = Aplicacion::find($id);

        if (!$aplicacion) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unidad no encontrada'
            ], 404);
        }

        return response()->json(new AplicacionResource($aplicacion), 200);
    }
    public function store(AplicacionRequest $request, RegistrarAplicacion $registrar)
    {
        $data = $request->validated();

        try {
            $aplicacion = $registrar($data);
        } catch (ValidationException $exception) {
            return response()->json([
                'message' => 'Datos erróneos. Por favor verifica los campos.',
                'errors' => $exception->errors(),
            ], 422);
        }

        if ($aplicacion === null) {
            return response()->json([
                'message' => 'Debe incluir al menos una unidad de cada producto del tratamiento.',
                'respuesta 1' => $data,
            ], 422);
        }

        return response()->json([
            'message' => 'Aplicación registrada correctamente.',
            'aplicacion' => new AplicacionResource($aplicacion),
        ], 201);
    }

    /** Elimina el registro y sus vínculos sin revertir el estado de las unidades de inventario. */
    public function destroy(Aplicacion $aplicacion): Response
    {
        $aplicacion->delete();

        return response()->noContent();
    }

    /**
     * Devuelve el desglose de gasto por producto para esta aplicación.
     */
    public function gastoPorProducto($id): JsonResponse
    {
        $aplicacion = Aplicacion::with('unidadProducto.productos', 'tratamiento.productos')
            ->findOrFail($id);

        $gasto = $aplicacion->calcularGastoPorProducto();

        return response()->json([
            'aplicacion_id' => $aplicacion->id,
            'litros'        => $aplicacion->litros,
            'gasto_por_producto' => $gasto,
        ]);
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

}

