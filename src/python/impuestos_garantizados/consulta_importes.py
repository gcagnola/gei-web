#!/usr/bin/env python3
"""Adaptador de lectura JSON para el mismo cálculo GIMB98; no escribe datos."""
import json
import sys
from decimal import Decimal as D
from motor_gimb98 import importe_inquilino, dinero


def calcular(fila):
    try:
        importe = D(fila['importe'])
        porcentaje = D(fila['porcentaje'])
        f = D(fila['factor'])
        if not all(v.is_finite() for v in (importe, porcentaje, f)):
            return None
        if importe < 0 or not 0 < porcentaje <= 100 or f <= 0:
            return None
        monto, _ = importe_inquilino(importe, porcentaje, fila['desde'], fila['hasta'], fila['inicio'], f)
        return dinero(monto)
    except (ValueError, ArithmeticError, TypeError, KeyError):
        return None


if __name__ == '__main__':
    print(json.dumps([calcular(fila) for fila in json.load(sys.stdin)]))
