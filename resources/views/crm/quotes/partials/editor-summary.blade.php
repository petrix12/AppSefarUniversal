<aside class="qw-summary" aria-label="Resumen del presupuesto">
    <div class="qw-summary-heading"><img src="{{ asset('img/logo2.png') }}" alt="Sefar Universal" width="116"><span>SU PROPUESTA</span></div>
    <span class="qw-kicker">Servicio seleccionado</span><h2 id="quote-summary-service">Seleccione un servicio</h2>
    <div class="qw-summary-rule"></div>
    <div class="qw-summary-row"><span>Honorarios</span><strong id="quote-subtotal">0,00 EUR</strong></div>
    <div class="qw-summary-row"><span>Impuestos</span><strong id="quote-tax">0,00 EUR</strong></div>
    <div class="qw-summary-total"><span>Total {{ !empty($mass)?'por representado':'' }}</span><strong id="quote-total">0,00 EUR</strong></div>
    <p id="quote-summary-validity" class="qw-summary-note"></p>
    <ul class="qw-included"><li><i class="fas fa-file-pdf" aria-hidden="true"></i> Presupuesto personalizado en PDF</li><li><i class="fas fa-credit-card" aria-hidden="true"></i> Pago total; los abonos disponibles dependen del importe</li><li><i class="fas fa-envelope" aria-hidden="true"></i> {{ !empty($mass)?'Envío individual por Amazon SES':'Envío desde el correo de la app' }}</li><li><i class="fas fa-history" aria-hidden="true"></i> Hasta 3 recordatorios cada 15 días</li></ul>
    <div class="qw-summary-bottom"><i class="fas fa-eye" aria-hidden="true"></i> Podrá revisarlo antes de enviarlo.</div>
</aside>
