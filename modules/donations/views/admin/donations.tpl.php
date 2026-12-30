<?php
/**
 * Corps de la liste des dons d'une campagne — SANS carte ni en-tête : l'enveloppe est posée par le
 * contrôleur via `admin_card()`, comme sur les autres écrans d'administration. Le bouton
 * « Ajouter un don » vit dans la barre d'outils de la page, une seule fois.
 */
$cid = $campaign['id'];
?>
<?php if (empty($donations)): ?>
	<?php echo $vide ?>
<?php else: ?>
<div class="table-responsive">
	<table class="table table-hover mb-0">
		<thead>
			<tr>
				<th><?php echo $this->lang('Donateur') ?></th>
				<th class="text-end"><?php echo $this->lang('Montant') ?></th>
				<th><?php echo $this->lang('Source') ?></th>
				<th class="text-center"><?php echo $this->lang('Statut') ?></th>
				<th class="text-center"><?php echo $this->lang('Visibilité') ?></th>
				<th><?php echo $this->lang('Date') ?></th>
				<th class="text-end"></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ($donations as $d):
				$status_badges = ['pending' => 'warning', 'completed' => 'success', 'refunded' => 'danger'];
				$en_partie     = $d['status'] !== 'refunded' && (float) $d['refunded_amount'] > 0;
			?>
			<tr>
				<td>
					<?php if ($d['is_anonymous']): ?>
						<i class="fas fa-user-secret text-muted"></i> <em><?php echo $this->lang('Anonyme') ?></em>
						<small class="text-muted">(<?php echo nf_texte($d['donor_name']) ?>)</small>
					<?php else: ?>
						<i class="fas fa-user"></i> <?php echo nf_texte($d['donor_name']) ?>
					<?php endif ?>
					<?php if (!empty($d['message'])): ?>
					<br><small class="text-muted"><i class="far fa-comment"></i> <?php echo nf_texte($d['message'], 80) ?></small>
					<?php endif ?>
				</td>
				<td class="text-end">
					<strong><?php echo number_format((float) ($en_partie ? $d['net'] : $d['amount']), 2, ',', ' ') ?> <?php echo nf_texte($d['currency']) ?></strong>
					<?php if ($en_partie): ?>
					<br><small class="text-muted"><?php echo $this->lang('%s remboursés', nf_texte(\NF\Modules\Donations\Models\Donations::montant($d['refunded_amount'], $d['currency']))) ?></small>
					<?php endif ?>
				</td>
				<td><?php echo match ($d['source']) { 'paypal' => icon('fab fa-paypal').' PayPal', 'kofi' => icon('fas fa-mug-hot').' Ko-fi', 'helloasso' => icon('fas fa-hand-holding-heart').' HelloAsso', 'tipeeestream' => icon('fas fa-video').' TipeeeStream', default => icon('fas fa-keyboard').' '.$this->lang('Manuel') } ?></td>
				<?php $status_labels = ['pending' => $this->lang('En attente'), 'completed' => $this->lang('Validé'), 'refunded' => $this->lang('Remboursé')]; ?>
				<td class="text-center"><span class="badge <?php echo badge_class($status_badges[$d['status']] ?? 'secondary') ?>"><?php echo $status_labels[$d['status']] ?? nf_texte($d['status']) ?></span><?php if ($en_partie): ?> <span class="badge text-bg-warning"><?php echo $this->lang('Remboursé en partie') ?></span><?php endif ?></td>
				<td class="text-center">
					<?php if ($d['is_public']): ?>
						<i class="far fa-eye text-success" title="<?php echo $this->lang('Public') ?>"></i>
					<?php else: ?>
						<i class="far fa-eye-slash text-muted" title="<?php echo $this->lang('Masqué') ?>"></i>
					<?php endif ?>
				</td>
				<td><small><?php echo timetostr('j F Y H:i', $d['created_at']) ?></small></td>
				<td class="text-end">
					<a class="btn btn-sm btn-outline-secondary" href="<?php echo url('admin/donations/donation/edit/'.$d['id']) ?>"><i class="fas fa-edit"></i></a>
					<a class="btn btn-sm btn-outline-danger" href="<?php echo url('admin/donations/donation/delete/'.$d['id']) ?>?_=<?php echo $csrf ?>" data-confirm="<?php echo $this->lang('Supprimer ce don ?') ?>"><i class="far fa-trash-alt"></i></a>
				</td>
			</tr>
			<?php endforeach ?>
		</tbody>
	</table>
</div>
<?php endif ?>
