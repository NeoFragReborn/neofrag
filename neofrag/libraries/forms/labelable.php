<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\NeoFrag\Libraries\Forms;

use NF\NeoFrag\Library;

/**
 * @method \NF\NeoFrag\Libraries\Label label(mixed ...$args) la bibliothèque Label, résolue par __call
 */
abstract class Labelable extends Library
{
	protected $_title;
	protected $_icon;
	protected $_placeholder;
	protected $_info;
	protected $_size;
	protected $_form;
	protected $_name;
	protected $_value;
	protected $_disabled;
	protected $_read_only;
	protected $_required;
	protected $_template = [];
	protected $_check  = [];
	protected $_filter  = [];
	protected $_errors = [];
	protected $_bind;

	public function __invoke($name)
	{
		$this->_name = $name;

		$this->_template[] = function(&$input){
			$input	->attr_if($id = $this->id(), 'id', $id)
					->attr('name', $this->_name);

			if ($this->_bind)
			{
				$this	->js('form')
						->js('form_bind');

				$input->attr('data-bind');
			}
		};

		$this->_check[] = function($post, &$data){
			if ($this->_disabled || $this->_read_only)
			{
				return FALSE;
			}
		};

		$this->_check[] = function($post, &$data){
			if ($this->_required && (!isset($post[$this->_name]) || $post[$this->_name] === ''))
			{
				$this->_errors[] = $this->lang('Veuillez remplir ce champ');
			}

			if (isset($post[$this->_name]))
			{
				$this->_value = $data[$this->_name] = $post[$this->_name];
			}
		};

		return $this;
	}

	public function __call($name, $args)
	{
		// `default` reste servi ici (héritage de PHP 5.6, où un mot réservé ne pouvait pas nommer une méthode).
		if ($name == 'default')
		{
			return $this->_value;
		}

		return parent::__call($name, $args);
	}

	public function __toString()
	{
		$input = NULL;

		foreach ($this->_template as $template)
		{
			if (call_user_func_array($template, [&$input]) === FALSE)
			{
				break;
			}
		}

		if (!($input = (string)$input) || !$this->_form)
		{
			return $input;
		}

		$display = $this->_form->display();

		return parent	::html()
						->attr('class', 'nf-field')
						->append_attr_if($this->_errors, 'class', 'nf-field-invalid')
						->append_attr_if($this->_size, 'class', $this->_size)
						->content($this	->array
										->append_if(($label = (string)$this->_label()) && !($display & \NF\NeoFrag\Libraries\Form2::FORM_COMPACT), function() use ($label){
											return parent	::html(($multiple = is_a($this, 'NF\NeoFrag\Libraries\Forms\Multiple')) ? 'legend' : 'label')
															->attr('class', 'col-form-label')
															->attr_if(!$multiple, 'for', $this->_form->token().'_'.$this->_name)
															->content($label);
										})
										->append($input)
										// Le message d'erreur, sous le champ et en clair, quel que soit l'affichage : hors du mode
										// compact, il ne se lisait que dans une bulle ouverte au survol du libellé — un téléphone n'a
										// pas de survol, et le membre voyait une icône sans savoir pourquoi son envoi était refusé
										// (0.34, 2026-10-09). La bulle ne porte plus que l'aide du champ.
										->append_if($this->_errors, function(){
											return parent	::html()
															->attr('class', 'nf-field-error form-text text-danger')
															->content($this->label(implode('<br />', $this->_errors), 'fas fa-exclamation-triangle'));
										})
						)
						->__toString();
	}

	public function id()
	{
		if ($this->_form)
		{
			return $this->_form->token().'_'.$this->_name;
		}
	}

	/** Refuse la saisie de ce champ après coup, avec sa raison. */
	public function refuser(string|\Stringable $raison): void
	{
		$this->_errors[] = (string) $raison;
	}

	public function check($post, &$data = [])
	{
		if (is_a($post, 'closure'))
		{
			$callback = $post;

			$this->_check[] = function($post, $data) use (&$callback){
				if ($error = $callback($post, $data))
				{
					$this->_errors[] = $error;
				}
			};

			return $this;
		}
		else
		{
			foreach ($this->_check as $check)
			{
				if ($check($post, $data) === FALSE)
				{
					break;
				}
			}

			return empty($this->_errors);
		}
	}

	public function bind($callback = NULL)
	{
		if (func_num_args())
		{
			$this->_bind = $callback;
		}
		else
		{
			return $this->_bind;
		}

		return $this;
	}

	public function name()
	{
		return $this->_name;
	}

	public function title($title, $icon = NULL)
	{
		$this->_title = $this->lang($title);
		$this->_icon  = $icon;
		return $this;
	}

	public function placeholder($placeholder)
	{
		$this->_placeholder = $this->lang($placeholder);
		return $this;
	}

	public function info($info)
	{
		$this->_info = $this->lang($info);
		return $this;
	}

	public function size($size = '')
	{
		if (func_get_args())
		{
			$this->_size = $size;
			return $this;
		}
		else
		{
			return $this->_size;
		}
	}

	public function form2($form)
	{
		$this->_form = $form;
		return $this;
	}

	public function value($value, $erase = FALSE)
	{
		if ($this->_value === NULL || $erase)
		{
			$this->_value = $value;
		}

		return $this;
	}

	public function disabled()
	{
		$this->_disabled = TRUE;
		return $this;
	}

	public function read_only()
	{
		$this->_read_only = TRUE;
		return $this;
	}

	public function required()
	{
		$this->_required = TRUE;
		return $this;
	}

	public function filter()
	{
		if ($filter = func_get_args())
		{
			$this->_filter = $filter;
			return $this;
		}
		else
		{
			return $this->_filter;
		}
	}

	public function errors()
	{
		return $this->_errors;
	}

	protected function _label()
	{
		// L'icône d'erreur sur un libellé qui a un titre seulement : sans titre (le captcha), elle restait seule au-dessus
		// du champ, et le message s'écrit désormais dessous.
		$label = $this->label($this->_title, $this->_errors && $this->_title ? 'fas fa-exclamation-triangle' : $this->_icon);

		// La bulle, au survol du libellé, ne porte que l'aide du champ : son erreur s'écrit sous le champ (__toString()).
		if ($this->_info)
		{
			$label	->icon_if(!$this->_errors, $icon = 'fas fa-info-circle text-info')
					->attr('data-bs-toggle',    'popover')
					->attr('data-bs-trigger',   'hover')
					->attr('data-bs-placement', 'auto')
					->attr('data-bs-html',      'true')
					// codage: du HTML posé dans un attribut — le décoder réveillerait les balises qu’il cite
					->attr('data-bs-content',   utf8_htmlentities((string) $this->label($this->_info, $icon)));
		}

		// L'étoile ne se pose que sur un libellé EXISTANT : elle signale qu'un champ nommé est
		// obligatoire, elle ne dit rien toute seule. Les champs sans titre — l'avatar et la photo
		// de couverture de l'espace membre — affichaient une étoile orpheline flottant au-dessus
		// de l'image, sans que rien n'indique à quoi elle se rapportait.
		if ($this->_required && trim(strip_tags((string)$label)) !== '')
		{
			$label .= '<em>*</em>';
		}

		return $label;
	}

	protected function _placeholder(&$input, $placeholder = 'placeholder')
	{
		$input->attr_if($this->_placeholder, $placeholder, $this->_placeholder);

		if ($this->_form && ($this->_form->display() & \NF\NeoFrag\Libraries\Form2::FORM_COMPACT))
		{
			$input->attr($placeholder, $this->_title ?: $this->_placeholder);
		}
	}
}
