<?php
namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class CatalogoImpuestosController extends Controller
{
    private function autorizar(Request $request): void
    {
        $u = $request->user();
        abort_unless($u?->activo && $u->perfil?->puedeVerModulo('OPCIONES_SETEOS')
            && Gate::allows('administrar-unificaciones')
            && count(array_intersect(['SF','ST'], array_map('strtoupper',$u->codigosSucursales()))) === 2,403);
    }
    public function index(Request $request)
    {
        $this->autorizar($request);
        return view('catalogo-impuestos.index',['tipos'=>DB::table('catalogo_impuestos')->orderBy('nombre')->orderBy('codigo_cobol')->get()]);
    }
    public function store(Request $request)
    {
        $this->autorizar($request);
        $request->merge(['codigo_cobol'=>strtoupper(trim((string)$request->input('codigo_cobol')))]);
        $datos=$request->validate(['codigo_cobol'=>'required|regex:/^[A-Z0-9]{2}$/|unique:catalogo_impuestos,codigo_cobol','nombre'=>'required|string|max:100','sigla'=>'required|string|max:20']);
        DB::table('catalogo_impuestos')->insert($datos+['activo'=>true,'created_at'=>now(),'updated_at'=>now()]);
        return back()->with('success','Denominación registrada.');
    }
    public function update(Request $request,string $codigo)
    {
        $this->autorizar($request);
        abort_unless(DB::table('catalogo_impuestos')->where('codigo_cobol',$codigo)->exists(),404);
        $datos=$request->validate(['nombre'=>'required|string|max:100','sigla'=>'required|string|max:20','activo'=>'required|boolean']);
        DB::table('catalogo_impuestos')->where('codigo_cobol',$codigo)->update($datos+['updated_at'=>now()]);
        return back()->with('success','Denominación actualizada.');
    }
}
