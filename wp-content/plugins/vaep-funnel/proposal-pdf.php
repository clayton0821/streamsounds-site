<?php
/* VAEP Funnel: detailed Live Sunday Mix proposal as a PDF (Dompdf). */
if (!defined('ABSPATH')) exit;

class VAEP_Proposal_PDF {
	static function e($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
	static function short_term($m) { return $m >= 12 ? ($m === 12 ? '1 year' : $m . ' mo') : ($m === 3 ? '90 days' : $m . ' months'); }
	static function money($n) { $n = (float) preg_replace('/[^0-9.]/', '', (string) $n); return '$' . number_format($n, $n == floor($n) ? 0 : 2); }

	/* Everything the document says, from the lead's own quote (falls back to the estimate). */
	static function data($L) {
		$q = is_array($L['quote'] ?? null) ? $L['quote'] : [];
		$e = is_array($L['estimate'] ?? null) ? $L['estimate'] : [];
		$lens = ['', '30 minutes', '1 hour', '1.5 hours', '2 hours'];
		$svc = (int) ($q['services'] ?? ($e['services'] ?? 1)) ?: 1;
		$len = $q['length'] ?? ($lens[(int) ($e['length_blocks'] ?? 0)] ?? '');
		$termTxt = $q['term'] ?? (!empty($e['term_months']) ? ((int) $e['term_months'] === 3 ? '90 days' : (int) $e['term_months'] . ' months') : '');
		$months = 3;
		if (preg_match('/(\d+)\s*month/i', $termTxt, $m)) $months = (int) $m[1];
		elseif (preg_match('/year/i', $termTxt)) $months = 12;
		elseif (preg_match('/90/', $termTxt)) $months = 3;
		$weeks = (int) round($months * 52 / 12);
		$total = (float) preg_replace('/[^0-9.]/', '', (string) ($q['total'] ?? ($L['estimate_total'] ?? 0)));
		$count = $weeks * $svc;
		$avg = !empty($q['avg_per_service']) ? (float) $q['avg_per_service'] : ($count ? $total / $count : 0);
		$monthly = (float) preg_replace('/[^0-9.]/', '', (string) ($q['monthly'] ?? 0));
		$upfront = $q['upfront'] ?? '';
		$paidUp = (float) preg_replace('/[^0-9.]/', '', (string) ($q['paid_up_front'] ?? 0));
		$bundle = $q['plugin_bundle'] ?? 'no';
		return compact('svc', 'len', 'termTxt', 'months', 'weeks', 'total', 'count', 'avg', 'monthly', 'upfront', 'paidUp', 'bundle');
	}

	static function html($L) {
		$d = self::data($L);
		$e = [__CLASS__, 'e'];
		$first = $L['first_name'] ?: 'there';
		$name = trim(($L['first_name'] ?? '') . ' ' . ($L['last_name'] ?? ''));
		$church = $L['church'] ?: 'Your church';
		$role = $L['role'] ?? '';
		$date = wp_date('F j, Y');
		$no = 'LSM-' . gmdate('y') . '-' . str_pad((string) (int) $L['id'], 4, '0', STR_PAD_LEFT);
		$book = home_url('/talk-about-your-livestream/');
		$hear = home_url('/livestream-mix-solutions-b/');
		$calc = home_url('/livestream-mix-cost-calculator/');
		$svcWord = $d['svc'] === 1 ? '1 service a week' : $d['svc'] . ' services a week';
		$discount = $d['months'] >= 12 ? 'Your 1-year term includes our 20% term discount.' : ($d['months'] >= 6 ? 'Your 6-month term includes our 10% term discount.' : '');

		$pay = [];
		if ($d['monthly'] > 0) {
			$pay[] = ['Up front', $d['upfront'] ?: ($d['paidUp'] ? self::money($d['paidUp']) : 'Nothing up front')];
			$pay[] = ['Monthly', self::money($d['monthly']) . ' a month for ' . $d['months'] . ' months'];
		} else {
			$pay[] = ['Paid up front', 'One payment, about ' . self::money(round($d['total'] / max(1, $d['months']))) . ' a month'];
		}
		if ($d['bundle'] && $d['bundle'] !== 'no') $pay[] = ['Pro plugin bundle', $d['bundle'] === 'financed' ? 'Included, spread over your term' : 'Included, paid up front'];
		$pay[] = ['Average per service', self::money(round($d['avg']))];

		$rows = '';
		foreach ([['Church', $church], ['Prepared for', $name . ($role ? ', ' . $role : '')], ['Services', $svcWord], ['Length of each service', $d['len']], ['Term', $d['termTxt']], ['Services covered', 'About ' . $d['count'] . ' services over ' . $d['weeks'] . ' weeks'], ['Average per service', self::money(round($d['avg']))]] as $r)
			if ($r[1] !== '') $rows .= '<tr><td class="k">' . $e($r[0]) . '</td><td class="v">' . $e($r[1]) . '</td></tr>';
		$payRows = '';
		foreach ($pay as $i => $r) $payRows .= '<tr' . ($i === count($pay) - 1 ? ' class="tot"' : '') . '><td class="k">' . $e($r[0]) . '</td><td class="v">' . $e($r[1]) . '</td></tr>';

		$included = [
			['A pro engineer, live, every Sunday', 'One of our engineers mixes only your livestream, live, during every service you stream. Fully remote.'],
			['A mix built for the stream', 'Made for earbuds, phones and laptop speakers, where your online church actually listens, not the big room.'],
			['Your in-room mix stays yours', 'Your team keeps running the room. We only touch what goes out to the stream.'],
			['Remote install, nothing to buy', 'We set everything up with you remotely. Install can start within 24 hours of signing up.'],
			['Your custom mix, approved by you', 'We take a multitrack recording of your first service. Our techs build the mix, Clayton finishes it personally, and you approve it.'],
			['Direct line to the team', 'A shared Slack channel and iMessage access to our team.'],
			['Always covered', 'A whole team behind your engineer, so you are covered when someone is out.'],
			['Extra services', 'Midweek services, Christmas and Easter covered at no extra charge, within reason.'],
		];
		$inc = '';
		foreach ($included as $i => $x) $inc .= ($i % 2 === 0 ? '<tr>' : '') . '<td class="inc"><div class="it">' . $e($x[0]) . '</div><div class="id">' . $e($x[1]) . '</div></td>' . ($i % 2 === 1 ? '</tr>' : '');

		$steps = [
			['Step 1', 'Quick call', '15 minutes by phone or video. We listen to a recent stream with you, talk through your mixer and team, and finalize this proposal together.'],
			['Step 2', 'Remote install', 'We connect your mixer to a computer at your sound booth and set everything up with you remotely. It can start within 24 hours.'],
			['Step 3', 'Your first Sunday', 'We record your first service in multitrack, so we can hear every mic and instrument on its own.'],
			['Step 4', 'Your custom mix', 'Our techs build your mix, Clayton finishes it, and you approve it. Most churches have a mix they love in about two weeks.'],
			['Step 5', 'Every Sunday after', 'Your engineer mixes your livestream live, every service, while your team focuses on the room.'],
		];
		$tl = '';
		foreach ($steps as $s) $tl .= '<tr><td class="sn">' . $e($s[0]) . '</td><td class="st"><b>' . $e($s[1]) . '</b><br>' . $e($s[2]) . '</td></tr>';

		$quotes = [
			['When I first saw the ads online, I honestly didn\'t think a company could deliver this level of quality at that price point. But I was wrong. We\'ve been with Stream Sounds for over a year now, and we couldn\'t be happier.', 'Joseph Cafeo, Worship Director'],
			['The set up was easy... even for volunteers with very little experience. I highly recommend them!', 'Jo\'Ni Kelley, New Life Community Church'],
			['Allows me to assign volunteers to crucial in-person roles, week after week.', 'Derek Volkmann'],
			['There has been a night and day difference in our online sound. A worthy investment!', 'John Dunn'],
		];
		$qt = '';
		foreach ($quotes as $q) $qt .= '<div class="q"><div class="qt">&ldquo;' . $e($q[0]) . '&rdquo;</div><div class="qc">' . $e($q[1]) . '</div></div>';

		ob_start(); ?>
<!DOCTYPE html><html><head><meta charset="utf-8"><style>
@page { margin: 0; }
body { margin: 0; font-family: Helvetica, Arial, sans-serif; color: #1d1d1f; font-size: 10.5pt; line-height: 1.45; }
.page { padding: 54pt 56pt 64pt; page-break-after: always; position: relative; }
.page.last { page-break-after: auto; }
.foot { position: fixed; bottom: 22pt; left: 56pt; right: 56pt; font-size: 8pt; color: #8e8e93; border-top: 0.6pt solid #e5e5ea; padding-top: 6pt; }
.foot .r { float: right; }
.cover { background: #0B1220; color: #fff; height: 792pt; padding: 0; page-break-after: always; position: relative; }
.cover .in { padding: 70pt 60pt 0; }
.brand { font-size: 13pt; font-weight: bold; letter-spacing: 0.5pt; }
.brand span { color: #8FB8FF; }
.kick { margin-top: 150pt; color: #8FB8FF; font-size: 10pt; letter-spacing: 2pt; text-transform: uppercase; font-weight: bold; }
.ct { font-size: 40pt; line-height: 1.08; font-weight: bold; margin: 10pt 0 14pt; }
.cs { font-size: 13pt; color: #c7c7cc; width: 400pt; }
.cbox { position: absolute; left: 60pt; right: 60pt; bottom: 70pt; border-top: 0.8pt solid #2c3650; padding-top: 16pt; }
.cbox td { color: #c7c7cc; font-size: 9.5pt; padding-right: 30pt; vertical-align: top; }
.cbox b { display: block; color: #fff; font-size: 11pt; margin-top: 2pt; }
h1 { font-size: 22pt; line-height: 1.15; margin: 0 0 6pt; color: #0B1220; }
h2 { font-size: 13pt; margin: 22pt 0 8pt; color: #0B1220; }
.lede { font-size: 11.5pt; color: #3a3a3c; margin: 0 0 14pt; }
.eyebrow { color: #0A4FD6; font-size: 8.5pt; letter-spacing: 1.6pt; text-transform: uppercase; font-weight: bold; margin-bottom: 6pt; }
table { border-collapse: collapse; width: 100%; }
.sum td { padding: 7pt 0; border-bottom: 0.6pt solid #e5e5ea; }
.sum .k { color: #6e6e73; width: 44%; }
.sum .v { font-weight: bold; }
.sum tr.tot td { border-bottom: none; border-top: 1.2pt solid #0B1220; font-size: 13pt; padding-top: 9pt; }
.big { background: #F2F6FF; border: 0.8pt solid #D6E2FF; border-radius: 8pt; padding: 16pt 18pt; margin: 14pt 0; }
.big table { width: 100%; }
.big .n { font-size: 26pt; font-weight: bold; color: #0A4FD6; line-height: 1; }
.big .l { color: #3a3a3c; font-size: 10pt; margin-top: 4pt; }
.big td { vertical-align: top; width: 33%; padding-right: 10pt; }
.inc { width: 50%; vertical-align: top; padding: 0 14pt 12pt 0; }
.it { font-weight: bold; color: #0B1220; padding-left: 12pt; position: relative; }
.it:before { content: ""; position: absolute; left: 0; top: 4pt; width: 6pt; height: 6pt; background: #0A4FD6; border-radius: 3pt; }
.id { color: #3a3a3c; font-size: 9.5pt; padding-left: 12pt; margin-top: 2pt; }
.flow td { text-align: center; vertical-align: middle; font-size: 9pt; color: #3a3a3c; }
.flow .bx { border: 0.8pt solid #d2d2d7; background: #f5f5f7; border-radius: 6pt; padding: 10pt 4pt; font-weight: bold; color: #0B1220; font-size: 9.5pt; }
.flow .bx.b { background: #0A4FD6; border-color: #0A4FD6; color: #fff; }
.flow .ar { color: #0A4FD6; font-size: 13pt; font-weight: bold; width: 16pt; }
.tl td { padding: 8pt 0; border-bottom: 0.6pt solid #e5e5ea; vertical-align: top; }
.tl .sn { width: 60pt; color: #0A4FD6; font-weight: bold; font-size: 9pt; letter-spacing: 0.5pt; text-transform: uppercase; padding-top: 9pt; }
.tl .st { color: #3a3a3c; }
.tl .st b { color: #0B1220; font-size: 11pt; }
.need td { vertical-align: top; width: 33%; padding-right: 12pt; }
.need .nb { border-top: 2pt solid #0A4FD6; padding-top: 8pt; }
.need b { color: #0B1220; display: block; margin-bottom: 3pt; }
.mix { color: #3a3a3c; }
.q { border-left: 2.5pt solid #0A4FD6; padding: 2pt 0 2pt 12pt; margin: 0 0 14pt; }
.qt { font-size: 11pt; color: #1d1d1f; }
.qc { font-size: 9pt; color: #6e6e73; margin-top: 4pt; }
.cta { background: #0B1220; color: #fff; border-radius: 10pt; padding: 20pt 22pt; margin-top: 18pt; }
.cta h2 { color: #fff; margin: 0 0 6pt; font-size: 15pt; }
.cta p { color: #c7c7cc; margin: 0 0 10pt; }
.cta a { color: #8FB8FF; font-weight: bold; text-decoration: none; }
.note { color: #6e6e73; font-size: 9pt; }
.sig { margin-top: 18pt; }
.sig b { color: #0B1220; }
</style></head><body>

<div class="foot">Stream Sounds &middot; Live Sunday Mix proposal for <?php echo $e($church); ?> &middot; <?php echo $e($no); ?><span class="r">streamsounds.io</span></div>

<div class="cover"><div class="in">
	<div class="brand">Stream Sounds <span>&middot; Live Sunday Mix</span></div>
	<div class="kick">Livestream mixing proposal</div>
	<div class="ct"><?php echo $e($church); ?></div>
	<div class="cs">A pro engineer mixing your livestream live, every Sunday, so your online church hears what it&rsquo;s like to be in the room.</div>
	<div class="cbox"><table><tr>
		<td>Prepared for<b><?php echo $e($name ?: $first); ?></b></td>
		<td>Date<b><?php echo $e($date); ?></b></td>
		<td>Proposal<b><?php echo $e($no); ?></b></td>
		<td>From<b>Clayton Gregory</b></td>
	</tr></table></div>
</div></div>

<div class="page">
	<div class="eyebrow">A note before we start</div>
	<h1>Hi <?php echo $e($first); ?>, thanks for asking for a proposal.</h1>
	<p class="lede">Here&rsquo;s the problem we solve: your sound person can&rsquo;t mix the room and the stream at the same time. The room has the help of the air, the subs and the people around you. None of that makes it onto Facebook or YouTube. So one of our engineers mixes only your livestream, live, every Sunday, fully remote. Your in-room mix stays with your team.</p>
	<p>I&rsquo;m Clayton Gregory. I&rsquo;ve played music since I was eleven and produced records since sixteen. I learned church audio as a tech director, and since COVID my team and I have mixed church livestreams full time. Today we have 41 engineers and team leads mixing churches every Sunday, and we&rsquo;ve served 159 churches across every style of worship. Every mix we build, I finish personally, so your stream sounds like your church.</p>

	<h2>Your plan at a glance</h2>
	<div class="big"><table><tr>
		<td><div class="n"><?php echo $e($d['svc']); ?>x</div><div class="l">services a week<?php echo $d['len'] ? ', ' . $e($d['len']) . ' each' : ''; ?></div></td>
		<td><div class="n"><?php echo $e(self::money(round($d['avg']))); ?></div><div class="l">average per service</div></td>
		<td><div class="n"><?php echo $e(self::short_term($d['months'])); ?></div><div class="l">term</div></td>
	</tr></table></div>
	<table class="sum"><?php echo $rows; ?></table>
</div>

<div class="page">
	<div class="eyebrow">What&rsquo;s included</div>
	<h1>Everything in your price</h1>
	<p class="lede">No setup fee and nothing to buy. Install, the multitrack recording of your first service, your custom mix build and revisions are all included.</p>
	<table><?php echo $inc; ?></table>

	<h2>How it works</h2>
	<table class="flow"><tr>
		<td><div class="bx">Your mixer</div></td><td class="ar">&gt;</td>
		<td><div class="bx">USB cable</div></td><td class="ar">&gt;</td>
		<td><div class="bx">Computer at your booth</div></td><td class="ar">&gt;</td>
		<td><div class="bx b">Our engineer, live</div></td><td class="ar">&gt;</td>
		<td><div class="bx">Your livestream</div></td>
	</tr></table>
	<p class="note" style="margin-top:8pt">Your mixer sends every mic and instrument to a computer at your sound booth. Our engineer mixes those channels live, just for the stream, and the finished mix goes out to your stream. The mix in your room doesn&rsquo;t change.</p>
</div>

<div class="page">
	<div class="eyebrow">Your first 30 days</div>
	<h1>From yes to a mix you love</h1>
	<table class="tl"><?php echo $tl; ?></table>

	<h2>What you&rsquo;ll need</h2>
	<table class="need"><tr>
		<td><div class="nb"><b>A digital mixer</b>The one you already have. We confirm the exact setup for your model on our call.</div></td>
		<td><div class="nb"><b>A computer at the booth</b>Mac or Windows, connected to your mixer and to the internet during services.</div></td>
		<td><div class="nb"><b>A USB cable</b>Most mixers need only a USB-A to USB-B cable. A few models use a small adapter, and we&rsquo;ll tell you if yours does.</div></td>
	</tr></table>

	<h2>Works with the mixer you already have</h2>
	<p class="mix">Behringer, Midas, Allen &amp; Heath, PreSonus, Yamaha, Soundcraft, Mackie and Dante setups, including the X32, M32, WING, SQ, TF and StudioLive series.</p>
</div>

<div class="page">
	<div class="eyebrow">Your investment</div>
	<h1><?php echo $d['monthly'] > 0 ? $e(self::money($d['monthly'])) . ' a month' : $e(self::money(round($d['avg']))) . ' per service'; ?></h1>
	<p class="lede"><?php echo $e($svcWord); ?><?php echo $d['len'] ? ', ' . $e($d['len']) . ' each' : ''; ?>, for <?php echo $e($d['termTxt'] ?: 'your term'); ?>, at an average of <?php echo $e(self::money(round($d['avg']))); ?> per service. <?php echo $e($discount); ?></p>
	<table class="sum"><?php echo $payRows; ?></table>
	<p class="note" style="margin-top:10pt">This is the price you built on our calculator. We finalize it together on our call. Want to try a different number of services, length or term? Change your answers any time at <?php echo $e(preg_replace('#^https?://#', '', $calc)); ?></p>

	<h2>What churches say</h2>
	<?php echo $qt; ?>
	<p class="note">Hear real churches before and after, straight from their own YouTube accounts: <?php echo $e(preg_replace('#^https?://#', '', $hear)); ?></p>
</div>

<div class="page last">
	<div class="eyebrow">Next step</div>
	<h1>Let&rsquo;s talk for 15 minutes</h1>
	<p class="lede">On our call we&rsquo;ll listen to a recent stream with you, talk through your mixer and your team, answer your questions and finalize this proposal together. There&rsquo;s no obligation.</p>
	<div class="cta">
		<h2>Book your call</h2>
		<p>Pick a time that works for you, by phone or video.</p>
		<a href="<?php echo $e($book); ?>"><?php echo $e(preg_replace('#^https?://#', '', $book)); ?></a>
	</div>
	<h2>Questions before then?</h2>
	<p>Just reply to the email this proposal came with, and it comes straight to me.</p>
	<div class="sig">Thanks for considering us, <?php echo $e($first); ?>. I&rsquo;d love to help <?php echo $e($church === 'Your church' ? 'your church' : $church); ?> sound like you&rsquo;re in the room.<br><br><b>Clayton Gregory</b><br>Founder, Stream Sounds<br>streamsounds.io</div>
</div>

</body></html>
<?php
		return ob_get_clean();
	}

	/* Writes the PDF to a temp file and returns its path, or '' on failure. */
	static function file($L) {
		try {
			require_once __DIR__ . '/vendor/autoload.php';
			$tmp = trailingslashit(get_temp_dir()) . 'vaep-pdf';
			wp_mkdir_p($tmp);
			$opt = new \Dompdf\Options();
			$opt->set('isRemoteEnabled', false);
			$opt->set('defaultFont', 'Helvetica');
			$opt->set('tempDir', $tmp);
			$opt->set('fontCache', $tmp);
			$opt->set('chroot', __DIR__);
			$pdf = new \Dompdf\Dompdf($opt);
			$pdf->loadHtml(self::html($L), 'UTF-8');
			$pdf->setPaper('letter', 'portrait');
			$pdf->render();
			$slug = sanitize_file_name(($L['church'] ?: 'Church') . ' Live Sunday Mix Proposal');
			$dir = $tmp . '/' . wp_generate_password(10, false); wp_mkdir_p($dir);
			$path = $dir . '/' . $slug . '.pdf';
			file_put_contents($path, $pdf->output());
			return $path;
		} catch (\Throwable $t) {
			error_log('VAEP PDF: ' . $t->getMessage());
			return '';
		}
	}
}
