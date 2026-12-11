#!/usr/bin/env python3
"""Simulación GIMB98, sin modificar COBOL, PostgreSQL ni publicar PDF.
Parámetros monetarios provisionales: confirmar PIC y tablas COBOL.
"""
import argparse
import hashlib
from parametros_cobol import leer_parametros
from contabilidad_gimb98 import simular_contabilidad
from datetime import date
import json
from collections import Counter, defaultdict
from decimal import Decimal as D, ROUND_HALF_UP
from pathlib import Path

CENT = D('.01')
ZERO = D(0)
TIPOS = {'SS':'AG.SANTAF','II':'I. INMOB.','TM':'T. MUNIC.','GN':'GAS NAT.','CL':'CLOACAS','PV':'PAVIMENT'}
ESPECIALES = {'12020010006','22020010004'}

def red(v): return v.quantize(CENT, rounding=ROUND_HALF_UP)
def factor(v, f): return red(red(v / f) * f)
def dinero(v): return f'{v:.2f}'
def num(s, campo):
    if not s.isdigit(): raise ValueError(f'{campo}: no numérico {s!r}')
    return D(s)
def dias(s):
    if len(s) != 8 or not s.isdigit(): raise ValueError(f'Fecha COBOL no numérica: {s!r}')
    return int(s[4:])*360 + int(s[2:4])*30 + int(s[:2])
def rows(path, largo, exacto=True):
    with path.open('rb') as f:
        for n,b in enumerate(f,1):
            b=b.rstrip(b'\r\n')
            if (exacto and len(b)!=largo) or len(b)<largo:
                raise ValueError(f'{path}:{n}: longitud {len(b)}, esperado {largo}'+(' exactos' if exacto else ' mínimos'))
            yield b.decode('latin-1')
def index(rs, clave):
    result={}
    for r in rs:
        k=clave(r)
        if k in result: raise ValueError(f'Clave duplicada: {k!r}')
        result[k]=r
    return result

def importe_inquilino(importe, porcentaje, desde, hasta, inicio, f):
    """Cálculo compartido de CALCULAR-PORCENT / VEO-INI-CONTR."""
    monto = red(importe * porcentaje / 100)
    prorrateado = False
    if porcentaje:
        di = dias(hasta) - dias(inicio)
        dc = dias(hasta) - dias(desde)
        if dc <= 0 or di < 0:
            raise ValueError(f'Prorrateo ambiguo (PIC/signo pendiente): inicio={inicio}, desde={desde}, hasta={hasta}')
        if di < dc:
            monto = red(monto * D(di) / D(dc))
            prorrateado = True
    return factor(monto, f), prorrateado

def reparto(importe, desde, hasta, distribuciones, inquilinos, f, avisos):
    porc=D(100); cargo=importe; detalle=[]
    for r in sorted(distribuciones, key=lambda r:r[21:32]):
        cuenta=r[21:32]; p=num(r[32:37], 'IPORCENT')/100
        inq=inquilinos.get(cuenta); motivo='APLICA'; original=p
        if inq is None:
            p=ZERO; motivo='NO_EN_MAESTRO'; avisos[motivo]+=1
        elif inq[144:145]=='B' or inq[119:122]=='999':
            p=ZERO; motivo='BAJA_O_INDICE_999'; avisos[motivo]+=1
        porc=max(ZERO,porc-p)
        inicio=inq[325:333] if inq else None
        if p and inicio=='00000000': avisos['INICIO_CERO']+=1
        monto, prorrateado = importe_inquilino(importe,p,desde,hasta,inicio,f)
        if prorrateado:
            avisos['PRORRATEO_30_360']+=1; motivo='PRORRATEO'
        cargo=max(ZERO,cargo-monto)
        detalle.append({'cuenta':cuenta,'porcentaje_original':dinero(original),'porcentaje_aplicado':dinero(p),'importe_calculado':dinero(monto),'fecha_inicio_origen':inicio,'garantia_origen':r[37:38],'motivo':motivo})
    cargo=factor(cargo,f)
    # AUX-PORC se resta antes del prorrateo: no es necesariamente importe/suma.
    return porc if cargo>0 else ZERO,cargo,detalle

def main():
    a=argparse.ArgumentParser(description=__doc__)
    a.add_argument('--directorio',type=Path,required=True); a.add_argument('--maestros',type=Path,required=True)
    a.add_argument('--sucursal',choices=['SF','ST'],required=True)
    a.add_argument('--fecha',type=date.fromisoformat,required=True)
    a.add_argument('--periodo',required=True); a.add_argument('--factor',type=D)
    a.add_argument('--redondeo-comision',type=D); a.add_argument('--iva',type=D)
    a.add_argument('--parametros-cobol',type=Path)
    a.add_argument('--salida',type=Path,required=True); a.add_argument('--referencia',type=Path)
    args=a.parse_args()
    if not args.periodo.isdigit() or len(args.periodo)!=6 or not 1<=int(args.periodo[-2:])<=12: a.error('periodo AAAAMM inválido')
    if args.parametros_cobol:
        if any(v is not None for v in (
            args.factor,args.redondeo_comision,args.iva
        )):
            a.error('No combinar parametros COBOL y manuales')

        parametros = leer_parametros(args.parametros_cobol)
        args.factor = parametros['factor']
        args.iva = parametros['iva']
        comisiones = parametros['comisiones']
        modo_parametros = 'ARCHIVOS_COBOL'
    else:
        if any(v is None for v in (
            args.factor,args.redondeo_comision,args.iva
        )):
            a.error('Indicar parametros COBOL o los tres valores manuales')

        if args.factor<=0 or args.redondeo_comision<=0 or args.iva<0:
            a.error('Parametros invalidos')

        comisiones = [{
            'codigo':'22',
            'redondeo':args.redondeo_comision,
            'iva_contable':True,
        }]
        parametros = {
            'factor':args.factor,
            'iva':args.iva,
            'sobretasa':None,
            'comisiones':comisiones,
        }
        modo_parametros = 'MANUAL_PROVISIONAL'
    if not args.salida.resolve().is_relative_to(Path('/tmp')): a.error('salida fuera de /tmp')
    if args.fecha.strftime('%Y%m') != args.periodo:
        a.error('La fecha no corresponde al periodo')

    prefijo = {'SF':'1202','ST':'2202'}[args.sucursal]
    sucursal_cobol = {'SF':'1','ST':'2'}[args.sucursal]

    b=args.directorio; m=args.maestros

    archivos = {
        'MAEPART': b/'MAEPART.TXT',
        'NOVPART': b/'NOVPART.TXT',
        'IMPACAR': b/'IMPACAR.TXT',
        'INQUILINO': m/'INQUILINO.TXT',
        'PROPIETAR': m/'PROPIETAR.TXT',
    }

    if args.parametros_cobol:
        for nombre in ('INQREDONDE','INQIVA','TABLACOD'):
            archivos[nombre] = args.parametros_cobol / nombre

    huellas = {
        nombre: {
            'archivo': str(path.resolve()),
            'bytes': path.stat().st_size,
            'sha256': hashlib.sha256(path.read_bytes()).hexdigest()
        }
        for nombre, path in archivos.items()
    }
    mae=index(rows(b/'MAEPART.TXT',86),lambda r:r[:21]); nov=index(rows(b/'NOVPART.TXT',60),lambda r:r[:21]); imp=defaultdict(list)
    for r in index(rows(b/'IMPACAR.TXT',56),lambda r:r[:32]).values(): imp[r[:21]].append(r)
    inq=index(rows(m/'INQUILINO.TXT',333,False),lambda r:r[:11]); prop=index(rows(m/'PROPIETAR.TXT',198,False),lambda r:r[:11])
    avisos=Counter(); omit=Counter(); docs={}; errores=[]; cuentas_bloqueadas=set()
    for k,n in nov.items():
        p=mae.get(k)
        if p is None: omit['SIN_MAESTRO_PARTIDA']+=1; continue
        c=p[21:32]
        if not c.startswith(prefijo):
            omit['FUERA_ALCANCE_SUCURSAL']+=1
            continue
        if k[20]!=sucursal_cobol:
            avisos['SUCURSAL_FISCAL_DISTINTA']+=1
        if p[67]=='*': omit['BAJA_MAESTRO']+=1; continue
        pr=prop.get(c)
        if pr is None: omit['SIN_PROPIETARIO']+=1; cuentas_bloqueadas.add(c); continue
        try:
            bruto=num(n[23:34],'NIMPORTE')/100
            tasa=num(pr[145:148],'COMISIMPT')/10
            iva_tipo=int(num(pr[184:185],'TIPOIVAPRO'))
            porc,cargo,dist=reparto(bruto,n[42:50],n[50:58],imp.get(k,[]),inq,args.factor,avisos)
            # Hipótesis explícita: TCOMIMP=S, un código 22, precisión de centavos.
            com = ZERO
            iva = ZERO
            comisiones_partida = []
            for concepto in comisiones:
                parcial = factor(
                    red(bruto*tasa/100), concepto['redondeo']
                )
                iva_parcial = factor(
                    red(parcial*args.iva/100),args.factor
                )
                com += parcial
                iva += iva_parcial
                comisiones_partida.append({
                    'codigo': concepto['codigo'],
                    'neto': dinero(parcial),
                    'iva_impreso': dinero(iva_parcial),
                })
            com_pdf=com+iva if iva_tipo>2 else com
            if n[:2] not in TIPOS: raise ValueError('Tipo no implementado: '+n[:2])
        except (ValueError,ArithmeticError) as e:
            errores.append({'cuenta':c,'clave':k,'error':str(e)}); cuentas_bloqueadas.add(c); continue
        doc=docs.setdefault(c,{'cuenta':c,'propietario':pr[11:46].strip(),'periodo_aaaamm':args.periodo,'sede':args.sucursal,'fecha_proceso':args.fecha.isoformat(),'origen':'SIMULACION_GIMB98_NO_VALIDADA','tipo_iva':iva_tipo,'comision_tasa':dinero(tasa),'cuenta_especial_sin_debito':c in ESPECIALES,'items':[]})
        doc.setdefault('comisiones_por_partida', []).append({
            'clave_cobol': k,
            'conceptos': comisiones_partida,
        })
        doc['items'].append({'inmueble':p[32:67].strip(),'tipo':TIPOS[n[:2]],'periodo':n[21:23]+'/'+n[46:50],'partida':n[2:20].strip(),'clave_cobol':k,'importe':dinero(bruto),'porcentaje_propietario':dinero(porc),'importe_propietario':dinero(cargo),'comision_neta':dinero(com),'iva_comision':dinero(iva),'comision_impresa':dinero(com_pdf),'distribuciones':dist,'desde_origen':n[42:50],'hasta_origen':n[50:58]})
    for c in cuentas_bloqueadas: docs.pop(c,None)
    for doc in docs.values():
        for dest,src in [('total_impuestos','importe'),('total_propietario','importe_propietario'),('total_comision_iva','comision_impresa'),('comision_neta','comision_neta')]:
            doc[dest]=dinero(sum((D(i[src]) for i in doc['items']),ZERO))
    for doc in docs.values():
        if modo_parametros == 'ARCHIVOS_COBOL':
            doc['simulacion_contable'] = simular_contabilidad(
                doc, parametros
            )

    print('===== SIMULACION',args.sucursal,args.periodo,'=====')
    print('Maestros:',len(inq),'inquilinos;',len(prop),'propietarios')
    print('Novedades:',len(nov),'Omitidas:',dict(omit),'Cuentas bloqueadas:',len(cuentas_bloqueadas))
    print('Documentos simulados:',len(docs),'Renglones:',sum(len(d['items']) for d in docs.values()))
    for k in ['total_impuestos','total_propietario','total_comision_iva']:
        print(k,dinero(sum((D(d[k]) for d in docs.values()),ZERO)))
    print('Avisos distribución:',dict(avisos))
    for e in errores[:10]: print('ERROR:',e)
    for c,d in sorted(docs.items())[:10]: print(c,'items=',len(d['items']),'bruto=',d['total_impuestos'],'prop=',d['total_propietario'],'comision=',d['total_comision_iva'],'IVA tipo=',d['tipo_iva'])
    if args.referencia and args.referencia.is_file():
        refs={}
        for line in args.referencia.open(encoding='utf8'):
            if not line.strip(): continue
            d=json.loads(line); c=''.join(ch for ch in d['cuenta'] if ch.isdigit());
            if c.startswith(prefijo):
                if c in refs: raise ValueError('Referencia duplicada '+c)
                refs[c]=d
        campos=['total_impuestos','total_propietario','total_comision_iva']; matches=Counter(); dif=[]
        def items(d): return Counter((i['tipo'],i['partida'].strip(),i['periodo'],D(i['importe'])) for i in d['items'])
        for c in docs.keys() & refs.keys():
            d=docs[c]; r=refs[c]; ds={k:dinero(D(d[k])-D(r[k])) for k in campos}
            for k in campos: matches[k]+=D(ds[k])==0
            matches['renglones_base']+=items(d)==items(r)
            if any(D(v) for v in ds.values()) or items(d)!=items(r): dif.append({'cuenta':c,**ds,'renglones_base_iguales':items(d)==items(r)})
        print('===== COMPARACION REFERENCIA ====='); print('Referencia:',len(refs),'Comunes:',len(docs.keys()&refs.keys()),'Solo simulación:',len(docs.keys()-refs.keys()),'Solo referencia:',len(refs.keys()-docs.keys())); print('Coincidencias exactas:',dict(matches)); print('Primeras diferencias:',json.dumps(sorted(dif,key=lambda d:d['cuenta'])[:12],ensure_ascii=False))
    else: print('Sin referencia documental; NO VALIDADO')
    payload={'estado':'SIMULACION_NO_PUBLICABLE',
             'version_motor':'0.3.0',
             'sucursal':args.sucursal,
             'fecha_proceso':args.fecha.isoformat(),
             'huellas_archivos':huellas,
             'periodo':args.periodo,'fuentes':{'indices_exportados':str(b),'maestros':str(m)},'modo_parametros':modo_parametros,
             'parametros_calculo':parametros,'avisos':dict(avisos),'omitidas':dict(omit),'cuentas_bloqueadas':sorted(cuentas_bloqueadas),'errores':errores,'documentos':list(docs.values())}
    args.salida.write_text(json.dumps(payload,ensure_ascii=False,indent=2,default=str),encoding='utf8'); print('SALIDA:',args.salida); print('NO SE GENERARON MOVIMIENTOS NI PDF.')

if __name__=='__main__': main()
