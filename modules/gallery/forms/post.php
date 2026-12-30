<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

$this	->rule($this->form_image('image', 'gallery')
					->title('Image')
					->max(1600, 1600)
					->required()
		)
		->rule($this->form_text('title')
					->title('Titre de l\'image')
					->check(function($data){
						if (mb_strlen(nf_texte_compact((string) $data['title'])) > 100)
						{
							return NeoFrag()->lang('Ce texte est trop long : %d caractères au plus.', 100);
						}
					})
		)
		->rule($this->form_textarea('description')
					->title('Description')
					->rows(5)
					->editor()
		)
		->submit($this->lang('Ajouter l\'image'));
