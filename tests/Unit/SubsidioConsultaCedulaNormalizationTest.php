<?php

namespace Tests\Unit;

use App\Http\Controllers\Admin\SubsidioConsultaController;
use PHPUnit\Framework\TestCase;

class SubsidioConsultaCedulaNormalizationTest extends TestCase
{
    public function test_normalizes_cedulas_with_dots_commas_spaces_and_dashes(): void
    {
        $this->assertSame('5000845', SubsidioConsultaController::normalizeCedula('5.000.845'));
        $this->assertSame('4145173', SubsidioConsultaController::normalizeCedula('4.145,173'));
        $this->assertSame('4145173', SubsidioConsultaController::normalizeCedula(' 4,145.173 '));
        $this->assertSame('1234567', SubsidioConsultaController::normalizeCedula('1 234-567'));
        $this->assertSame('5000845', SubsidioConsultaController::normalizeCedula('5000845'));
        $this->assertSame('1455850Z', SubsidioConsultaController::normalizeCedula('1.455.850-z'));
        $this->assertSame('', SubsidioConsultaController::normalizeCedula(null));
        $this->assertSame('', SubsidioConsultaController::normalizeCedula('   '));
    }

    public function test_resolves_cer_est_labels_and_inactive_flags(): void
    {
        $emitido = SubsidioConsultaController::getCerEstInfo(1);
        $this->assertSame('Emitido Vigente', $emitido['label']);
        $this->assertFalse($emitido['inactivo']);

        $anulado = SubsidioConsultaController::getCerEstInfo(7);
        $this->assertSame('Anulado', $anulado['label']);
        $this->assertTrue($anulado['inactivo']);

        $vencido = SubsidioConsultaController::getCerEstInfo(2);
        $this->assertSame('Vencido', $vencido['label']);
        $this->assertTrue($vencido['inactivo']);

        $renuncia = SubsidioConsultaController::getCerEstInfo(8);
        $this->assertSame('Renuncia', $renuncia['label']);
        $this->assertTrue($renuncia['inactivo']);

        $prorrogado = SubsidioConsultaController::getCerEstInfo(9);
        $this->assertSame('Prorrogado', $prorrogado['label']);
        $this->assertFalse($prorrogado['inactivo']);
    }
}
