"""
Implementación de referencia INDEPENDIENTE del motor financiero, usada solo para derivar
los valores esperados de las pruebas (tests/Unit/MotorFinanciero). No comparte código con
app/Dominios/MotorFinanciero: usa aritmética racional exacta (fractions.Fraction) en vez de
BigDecimal con escala 20, y está escrita directamente desde las fórmulas de
docs/motor-financiero.md.

Uso:  python referencia_independiente.py   (imprime todos los casos)
"""
from fractions import Fraction as F


def r2(x, modo="half_up"):
    """Redondeo a centavos de un racional exacto (half_up = alejándose de cero en el empate)."""
    n = x * 100
    signo = -1 if n < 0 else 1
    n = abs(n)
    entero = n.numerator // n.denominator
    resto = n - entero
    if modo == "half_up" and resto >= F(1, 2):
        entero += 1
    if modo == "up" and resto > 0:
        entero += 1
    return F(signo * entero, 100)


def r0_up(x):
    """Redondeo al peso siguiente."""
    entero = x.numerator // x.denominator
    return F(entero + (1 if x - entero > 0 else 0))


def txt(x):
    return f"{x.numerator / x.denominator:.2f}" if (x * 100).denominator == 1 else str(x)


def frances(P, tasas, iva=F(0), iva_sobre=True, incluye_iva=False, redondeo_cuota=r2):
    """Cuota nivelada con tasas por periodo (anualidad generalizada)."""
    fac = (1 + iva) if (incluye_iva and iva_sobre) else 1
    producto, den = F(1), F(0)
    for r in reversed(tasas):
        den += producto
        producto *= 1 + r * fac
    C = redondeo_cuota(P * producto / den)
    filas, saldo = [], P
    for k, r in enumerate(tasas):
        i = r2(saldo * r)
        iv = r2(i * iva) if iva_sobre else F(0)
        cap = saldo if k == len(tasas) - 1 else C - i - (iv if incluye_iva else 0)
        filas.append((saldo, cap, i, iv, cap + i + iv, saldo - cap))
        saldo -= cap
    return C, filas


def mostrar(titulo, C, filas):
    print(f"== {titulo}: cuota {txt(C)}")
    for k, f in enumerate(filas, 1):
        print(k, *[txt(x) for x in f])


def frances_cuota_fija(P, tasas, C, extra_primera=F(0)):
    """Reducción de plazo: cuota fija C hasta agotar el saldo (la última absorbe)."""
    filas, saldo = [], P
    for k, r in enumerate(tasas):
        i = r2(saldo * r)
        cap = C - i
        ultima = k == len(tasas) - 1
        if ultima or cap >= saldo:
            cap = saldo
        i_total = i + (extra_primera if k == 0 else 0)
        filas.append((saldo, cap, i_total, F(0), cap + i_total, saldo - cap))
        saldo -= cap
        if saldo == 0:
            break
    return C, filas


def prepagos():
    # Crédito base: 10,000 al 12 % mensual 12; pagadas 3 cuotas; saldo 7,610.80; cuota 888.49
    saldo = F(761080, 100)
    print("== prepago 2,000 al inicio del periodo 4, reducción de cuota")
    mostrar("", *frances(saldo - 2000, [F(1, 100)] * 9))
    print("== prepago 2,000 al inicio del periodo 4, reducción de plazo")
    mostrar("", *frances_cuota_fija(saldo - 2000, [F(1, 100)] * 9, F(88849, 100)))
    extra = r2(saldo * F(1, 100) * F(15, 31))
    print("interés al abono 15/31:", txt(extra))
    tasas = [F(1, 100) * F(16, 31)] + [F(1, 100)] * 8
    C, filas = frances(saldo - 2000, tasas)
    filas[0] = (filas[0][0], filas[0][1], filas[0][2] + extra, F(0), filas[0][4] + extra, filas[0][5])
    mostrar("prepago a mitad de periodo (15-may), reducción de cuota", C, filas)
    mostrar("prepago a mitad de periodo (15-may), reducción de plazo", *frances_cuota_fija(saldo - 2000, tasas, F(88849, 100), extra))


def basicos():
    mostrar("10,000 12% mensual 12", *frances(F(10000), [F(1, 100)] * 12))
    mostrar("5,000 52% semanal 16 IVA 16%", *frances(F(5000), [F(52, 100) / 52] * 16, iva=F(16, 100)))
    mostrar("12,000 48% quincenal 6", *frances(F(12000), [F(2, 100)] * 6))
    dias = [28, 31, 30, 31, 30, 31]
    mostrar("10,000 36% Real360 desde 31-ene", *frances(F(10000), [F(36, 100) * d / 360 for d in dias]))
    mostrar("10,000 12% cuota con IVA", *frances(F(10000), [F(1, 100)] * 12, iva=F(16, 100), incluye_iva=True))
    mostrar("gracia capital: 12,000 2% x4", *frances(F(12000), [F(2, 100)] * 4))
    mostrar("gracia capitalizada: 12,484.80 2% x4", *frances(F(1248480, 100), [F(2, 100)] * 4))
    mostrar("apertura financiada 10,232 1% x12", *frances(F(10232), [F(1, 100)] * 12))
    mostrar("cuota al peso siguiente 10,000 1% x12", *frances(F(10000), [F(1, 100)] * 12, redondeo_cuota=r0_up))


def tir(A, pagos, iteraciones=200):
    """TIR periódica por bisección en racionales (independiente de la implementación PHP)."""
    lo, hi = F(-9, 10), F(10)
    for _ in range(iteraciones):
        m = (lo + hi) / 2
        m = F(round(m * 10**30), 10**30)  # acota el tamaño de los racionales
        vp = sum(b / (1 + m) ** (k + 1) for k, b in enumerate(pagos))
        if vp > A:
            lo = m
        else:
            hi = m
    return (lo + hi) / 2


def cats():
    _, filas = frances(F(10000), [F(1, 100)] * 12)
    pagos = [f[4] for f in filas]
    i = tir(F(10000), pagos)
    print("CAT 10,000 12% x12:", float(i), float((1 + i) ** 12 - 1))
    i = tir(F(9800), pagos)
    print("CAT con apertura 2% descontada:", float(i), float((1 + i) ** 12 - 1))
    pagos = [F(825)] * 16
    i = tir(F(10000), pagos)
    print("CAT global semanal 825 x16:", float(i), float((1 + i) ** 52 - 1))


if __name__ == "__main__":
    basicos()
    prepagos()
    cats()
