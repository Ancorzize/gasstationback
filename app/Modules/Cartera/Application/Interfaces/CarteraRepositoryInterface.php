<?php

namespace App\Modules\Cartera\Application\Interfaces;

use App\Models\Caja;
use App\Models\Cliente;
use App\Models\AbonoCartera;
use App\Models\MovimientoCaja;
use App\Models\MovimientoCartera;
use Illuminate\Support\Collection;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use App\Models\TurnoIslero;
use App\Models\Venta;
use App\Modules\Cartera\Application\DTOs\CreateAbonoCarteraDetalleDTO;
use App\Models\SaldoInicialCartera;
use App\Models\AplicacionAbonoSaldoInicial;
use App\Models\PrestamoCliente;
use App\Models\AplicacionAbonoPrestamo;
interface CarteraRepositoryInterface
{
    public function findClienteById(int $id): ?Cliente;

    public function updateCliente(Cliente $cliente, array $data): Cliente;

    public function createAbono(array $data): AbonoCartera;

    public function createMovimientoCartera(array $data): MovimientoCartera;

    public function paginateMovimientos(array $filters = [], int $perPage = 10): LengthAwarePaginator;

    public function getMovimientosByCliente(int $clienteId): Collection;

    public function createMovimientoCaja(array $data): MovimientoCaja;

    public function resumen(): array;

    public function getTurnoAbiertoByUser(int $userId): ?TurnoIslero;

    public function getCajaAbiertaByTipoAndDestino(string $tipoCaja, int $destinoRecaudoId): ?Caja;

    public function findCajaById(int $id): ?Caja;

    public function getVentasPendientesCliente(int $clienteId);


    public function createAbonoDetalle(CreateAbonoCarteraDetalleDTO $dto);

    public function updateVenta(Venta $venta, array $data): Venta;

    public function createSaldoInicial(array $data): SaldoInicialCartera;

    public function getSaldosInicialesPendientesCliente( int $clienteId );

    public function updateSaldoInicial( SaldoInicialCartera $saldoInicial,  array $data): SaldoInicialCartera;

    public function createAplicacionSaldoInicial( array $data): AplicacionAbonoSaldoInicial;

    public function createPrestamo(array $data): PrestamoCliente;

    public function findPrestamoById(int $id): ?PrestamoCliente;

    public function getPrestamos(array $filters = []): Collection;

    public function getPrestamosPendientesCliente(int $clienteId): Collection;

    public function updatePrestamo(PrestamoCliente $prestamo, array $data): PrestamoCliente;

    public function createAplicacionPrestamo(array $data): AplicacionAbonoPrestamo;
}