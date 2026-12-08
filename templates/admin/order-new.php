<?php
/**
 * FM-01 — manual booking form (admin desk entry).
 *
 * Progressive enhancement: with JS the form posts JSON to
 * /api/orders/manual after a live quote; without JS the native POST
 * to this same page renders a server-computed confirm step (the
 * amount_confirmed_cents echo contract is satisfied either way).
 *
 * @var \OCP\IL10N $l
 */
$_['pageTitle'] = $l->t('Add booking');
$_['pageHelp'] = $l->t('Register a phone or walk-in booking.');
$_['pageIcon'] = 'plus';
\OCA\BookingCheck\Support\Chrome::apply($_, 'orders');
include __DIR__ . '/../common/page-start.php';

$offerings = $_['offerings'] ?? [];
$prefill = is_array($_['prefill'] ?? null) ? $_['prefill'] : [];
$errors = is_array($_['errors'] ?? null) ? $_['errors'] : [];
$confirm = is_array($_['confirm'] ?? null) ? $_['confirm'] : null;
$pf = static fn (string $k, string $d = ''): string => (string)($prefill[$k] ?? $d);
$errAttr = static function (string $k) use ($errors): string {
	if (empty($errors[$k])) {
		return '';
	}
	return ' aria-invalid="true" aria-describedby="bck-manual-error-' . $k . '"';
};
$errHtml = static function (string $k) use ($errors, $l): string {
	if (empty($errors[$k])) {
		return '';
	}
	return '<p class="bck-field-error" id="bck-manual-error-' . $k . '" role="alert">'
		. htmlspecialchars($l->t($errors[$k]), ENT_QUOTES) . '</p>';
};
$money = static fn (int $c, string $cur): string => $cur . ' ' . number_format($c / 100, 2, ',', '.');
$urlGen = \OCP\Server::get(\OCP\IURLGenerator::class);
?>
<div class="bck-page-stack bck-page-stack--form">
	<div class="bck-callout bck-callout--info" role="note" id="bck-manual-teacher">
		<p class="bck-callout__text"><?php p($l->t('For phone and walk-in registrations — online bookings happen via the public link.')); ?></p>
		<button type="button" class="bck-btn bck-btn--secondary bck-btn--small" id="bck-manual-teacher-dismiss">
			<?php p($l->t('Got it')); ?></button>
	</div>

	<div class="bck-callout bck-callout--error" role="alert" id="bck-manual-summary"<?php if ($errors === []): ?> hidden<?php endif; ?>>
		<p class="bck-callout__text">
			<?php
			if ($errors !== []) {
				// errors without a matching field land here, keyed ones render inline
				$inlineKeys = ['offering_id', 'target_type', 'target_id', 'seats',
					'buyer_name', 'buyer_email', 'note', 'payment_mode'];
				$loose = array_values(array_filter(
					array_map(static fn ($k, $v) => in_array($k, $inlineKeys, true) ? null : $v,
						array_keys($errors), $errors)));
				p($loose === [] ? $l->t('Please check the highlighted fields.') : implode(' ', $loose));
			}
			?>
		</p>
	</div>

	<?php if ($confirm !== null): ?>
		<!-- no-JS confirm step: the server computed this total; the hidden
		     echo satisfies amount_confirmed_cents on the create call. -->
		<section class="bck-card" aria-labelledby="bck-manual-confirm-h">
			<div class="bck-card__header"><h2 id="bck-manual-confirm-h" class="bck-card__title"><?php p($l->t('Check and confirm')); ?></h2></div>
			<div class="bck-card__body">
				<p><?php p($l->t('The total was calculated on the server. Confirm it before the booking is created.')); ?></p>
				<p><strong><?php p($money((int)$confirm['totalCents'], (string)$confirm['currency'])); ?></strong></p>
				<form method="post" class="bck-form">
					<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>">
					<input type="hidden" name="confirm" value="1">
					<input type="hidden" name="offering_id" value="<?php p($pf('offering_id')); ?>">
					<input type="hidden" name="target_type" value="<?php p($pf('target_type')); ?>">
					<input type="hidden" name="target_id" value="<?php p($pf('target_id')); ?>">
					<input type="hidden" name="seats" value="<?php p($pf('seats', '1')); ?>">
					<input type="hidden" name="buyer_name" value="<?php p($pf('buyer_name')); ?>">
					<input type="hidden" name="buyer_email" value="<?php p($pf('buyer_email')); ?>">
					<input type="hidden" name="buyer_company" value="<?php p($pf('buyer_company')); ?>">
					<input type="hidden" name="buyer_locale" value="<?php p($pf('buyer_locale')); ?>">
					<input type="hidden" name="payment_mode" value="<?php p($pf('payment_mode', 'paid_manual')); ?>">
					<input type="hidden" name="send_confirmation" value="<?php p(!empty($prefill['send_confirmation']) ? '1' : '0'); ?>">
					<input type="hidden" name="note" value="<?php p($pf('note')); ?>">
					<input type="hidden" name="idem_token" value="<?php p($pf('idem_token') !== '' ? $pf('idem_token') : 'a' . bin2hex(random_bytes(12))); ?>">
					<input type="hidden" name="amount_confirmed_cents" value="<?php p((string)$confirm['totalCents']); ?>">
					<div class="bck-btn-row">
						<button type="submit" class="bck-btn bck-btn--primary"><?php p($l->t('Confirm booking')); ?></button>
						<a class="bck-btn bck-btn--secondary" href="<?php p($urlGen->linkToRoute('bookingcheck.order.newForm')); ?>"><?php p($l->t('Start over')); ?></a>
					</div>
				</form>
			</div>
		</section>
	<?php elseif ($offerings === []): ?>
		<div class="bck-empty-state">
			<p class="bck-empty-state__title"><?php p($l->t('Nothing to book yet')); ?></p>
			<p class="bck-empty-state__text"><?php p($l->t('Publish an offering with a date first, then come back here.')); ?></p>
		</div>
	<?php else: ?>
		<section class="bck-card" aria-labelledby="bck-manual-h">
			<div class="bck-card__header"><h2 id="bck-manual-h" class="bck-card__title"><?php p($l->t('Booking details')); ?></h2></div>
			<div class="bck-card__body">
				<form id="bck-manual-form" method="post" class="bck-form" novalidate>
					<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>">
					<input type="hidden" name="idem_token" id="bck-manual-idem" value="<?php p($pf('idem_token')); ?>">
					<input type="hidden" name="amount_confirmed_cents" id="bck-manual-amount" value="<?php p($pf('amount_confirmed_cents')); ?>">
					<input type="hidden" name="buyer_locale" id="bck-manual-locale" value="<?php p($pf('buyer_locale')); ?>">

					<fieldset class="bck-fieldset">
						<legend class="bck-fieldset__legend"><?php p($l->t('What')); ?></legend>
						<div class="bck-field-row">
							<div class="bck-field">
								<label class="bck-label" for="bck-manual-offering"><?php p($l->t('Offering')); ?></label>
								<select class="bck-select" id="bck-manual-offering" name="offering_id" required<?php p($errAttr('offering_id')); ?>>
									<option value=""><?php p($l->t('Choose…')); ?></option>
									<?php foreach ($offerings as $o): ?>
										<option value="<?php p((string)$o['id']); ?>" data-invoice="<?php p($o['invoicePay'] ? '1' : '0'); ?>"
											<?php if ($pf('offering_id') === (string)$o['id']): ?>selected<?php endif; ?>><?php p((string)$o['title']); ?></option>
									<?php endforeach; ?>
								</select>
								<?php print_unescaped($errHtml('offering_id')); ?>
							</div>
							<div class="bck-field">
								<label class="bck-label" for="bck-manual-target"><?php p($l->t('Date / slot')); ?></label>
								<select class="bck-select" id="bck-manual-target" name="target" required<?php p($errAttr('target_type') . $errAttr('target_id')); ?>>
									<option value=""><?php p($l->t('Choose…')); ?></option>
									<?php foreach ($offerings as $o): ?>
										<optgroup label="<?php p((string)$o['title']); ?>" data-offering="<?php p((string)$o['id']); ?>">
											<?php foreach ($o['targets'] as $t): ?>
												<option value="<?php p($t['type'] . ':' . $t['id']); ?>"
													data-offering="<?php p((string)$o['id']); ?>"
													data-remaining="<?php p((string)$t['remaining']); ?>"
													data-past="<?php p($t['past'] ? '1' : '0'); ?>"
													<?php if ($pf('target_type') . ':' . $pf('target_id') === $t['type'] . ':' . $t['id']): ?>selected<?php endif; ?>>
													<?php p($t['type'] === 'series'
														? (string)$t['starts_at'] . ' (' . $l->t('series') . ')'
														: (string)$t['starts_at']); ?>
													<?php p(' — ' . $l->n('%n seat left', '%n seats left', max(0, (int)$t['remaining']))); ?>
												</option>
											<?php endforeach; ?>
										</optgroup>
									<?php endforeach; ?>
								</select>
								<?php print_unescaped($errHtml('target_type')); ?>
							</div>
						</div>
						<div class="bck-field">
							<label class="bck-label" for="bck-manual-seats"><?php p($l->t('Seats')); ?></label>
							<input class="bck-input" id="bck-manual-seats" name="seats" type="number" min="1" max="50" step="1"
								value="<?php p($pf('seats', '1')); ?>" required<?php p($errAttr('seats')); ?>>
							<?php print_unescaped($errHtml('seats')); ?>
						</div>
					</fieldset>

					<fieldset class="bck-fieldset">
						<legend class="bck-fieldset__legend"><?php p($l->t('Who')); ?></legend>
						<div class="bck-field" id="bck-manual-buyer-lookup">
							<label class="bck-label" for="bck-manual-buyer-search"><?php p($l->t('Find previous person')); ?></label>
							<input class="bck-input" id="bck-manual-buyer-search" type="search" maxlength="190"
								autocomplete="off" spellcheck="false"
								placeholder="<?php p($l->t('Type a name or email')); ?>"
								aria-describedby="bck-manual-buyer-search-hint" aria-expanded="false" aria-autocomplete="list"
								aria-controls="bck-manual-buyer-results">
							<p class="bck-field__hint" id="bck-manual-buyer-search-hint"><?php p($l->t('Fill in someone who booked before. You can still change the details below.')); ?></p>
							<div id="bck-manual-buyer-results" class="bck-buyer-results" role="listbox" aria-label="<?php p($l->t('Previous people')); ?>" hidden></div>
							<p class="bck-field__hint" id="bck-manual-buyer-status" role="status" aria-live="polite"></p>
						</div>
						<div class="bck-field-row">
							<div class="bck-field">
								<label class="bck-label" for="bck-manual-name"><?php p($l->t('Participant name')); ?></label>
								<input class="bck-input" id="bck-manual-name" name="buyer_name" type="text" maxlength="190"
									value="<?php p($pf('buyer_name')); ?>" required autocomplete="name"<?php p($errAttr('buyer_name')); ?>>
								<?php print_unescaped($errHtml('buyer_name')); ?>
							</div>
							<div class="bck-field">
								<label class="bck-label" for="bck-manual-email"><?php p($l->t('Email')); ?></label>
								<input class="bck-input" id="bck-manual-email" name="buyer_email" type="email" maxlength="190"
									value="<?php p($pf('buyer_email')); ?>" autocomplete="email"
									aria-describedby="bck-manual-email-hint"<?php p($errAttr('buyer_email')); ?>>
								<p class="bck-field__hint" id="bck-manual-email-hint"><?php p($l->t('Only needed if you want to send a confirmation email.')); ?></p>
								<?php print_unescaped($errHtml('buyer_email')); ?>
							</div>
						</div>
						<div class="bck-field">
							<label class="bck-label" for="bck-manual-company"><?php p($l->t('Company (optional)')); ?></label>
							<input class="bck-input" id="bck-manual-company" name="buyer_company" type="text" maxlength="190"
								value="<?php p($pf('buyer_company')); ?>" autocomplete="organization"<?php p($errAttr('buyer_company')); ?>>
							<?php print_unescaped($errHtml('buyer_company')); ?>
						</div>
						<div class="bck-field">
							<label class="bck-label" for="bck-manual-note"><?php p($l->t('Staff note')); ?></label>
							<textarea class="bck-input" id="bck-manual-note" name="note" maxlength="2000" rows="2"
								aria-describedby="bck-manual-note-hint"<?php p($errAttr('note')); ?>><?php p($pf('note')); ?></textarea>
							<p class="bck-field__hint" id="bck-manual-note-hint"><?php p($l->t('Internal note on this booking — never emailed.')); ?></p>
							<?php print_unescaped($errHtml('note')); ?>
						</div>
					</fieldset>

					<fieldset class="bck-fieldset">
						<legend class="bck-fieldset__legend"><?php p($l->t('Payment')); ?></legend>
						<div class="bck-choice-cards" id="bck-manual-paymodes" role="radiogroup">
							<label class="bck-choice-card">
								<input type="radio" name="payment_mode" value="paid_manual"
									<?php if ($pf('payment_mode', 'paid_manual') === 'paid_manual'): ?>checked<?php endif; ?>>
								<span class="bck-choice-card__copy">
									<span class="bck-choice-card__title"><?php p($l->t('Paid')); ?></span>
									<span class="bck-choice-card__hint"><?php p($l->t('cash, card terminal or transfer already received')); ?></span>
								</span>
							</label>
							<label class="bck-choice-card" id="bck-paymode-invoice" hidden>
								<input type="radio" name="payment_mode" value="invoice_open"
									<?php if ($pf('payment_mode') === 'invoice_open'): ?>checked<?php endif; ?>>
								<span class="bck-choice-card__copy">
									<span class="bck-choice-card__title"><?php p($l->t('Invoice')); ?></span>
									<span class="bck-choice-card__hint"><?php p($l->t('participant pays later — open receivable')); ?></span>
								</span>
							</label>
							<label class="bck-choice-card" id="bck-paymode-free" hidden>
								<input type="radio" name="payment_mode" value="free"
									<?php if ($pf('payment_mode') === 'free'): ?>checked<?php endif; ?>>
								<span class="bck-choice-card__copy">
									<span class="bck-choice-card__title"><?php p($l->t('Free')); ?></span>
									<span class="bck-choice-card__hint"><?php p($l->t('no charge — only for a total of 0')); ?></span>
								</span>
							</label>
						</div>
						<?php print_unescaped($errHtml('payment_mode')); ?>
					</fieldset>

					<div class="bck-field">
						<label class="bck-checkbox">
							<input type="checkbox" id="bck-manual-send" name="send_confirmation" value="1"
								<?php if (!empty($prefill['send_confirmation'])): ?>checked<?php endif; ?>>
							<span><?php p($l->t('Send confirmation email')); ?></span>
						</label>
					</div>

					<div class="bck-field">
						<span class="bck-label"><?php p($l->t('Total')); ?></span>
						<strong id="bck-manual-total" class="bck-amount-due"><?php p($l->t('calculated automatically')); ?></strong>
					</div>

					<div class="bck-btn-row">
						<button type="submit" class="bck-btn bck-btn--primary" id="bck-manual-submit"><?php p($l->t('Create booking')); ?></button>
						<a class="bck-btn bck-btn--secondary" href="<?php p($urlGen->linkToRoute('bookingcheck.order.index')); ?>"><?php p($l->t('Cancel')); ?></a>
					</div>
				</form>
			</div>
		</section>
	<?php endif; ?>

	<div id="bck-manual-done" class="bck-card" hidden>
		<div class="bck-card__body">
			<h2 class="bck-card__title" id="bck-manual-done-h" tabindex="-1"></h2>
			<div class="bck-btn-row">
				<a class="bck-btn bck-btn--primary" id="bck-manual-open" href="#"><?php p($l->t('Open booking')); ?></a>
				<button type="button" class="bck-btn bck-btn--secondary" id="bck-manual-again"><?php p($l->t('Add another')); ?></button>
			</div>
		</div>
	</div>
</div>
<?php include __DIR__ . '/../common/page-end.php'; ?>
