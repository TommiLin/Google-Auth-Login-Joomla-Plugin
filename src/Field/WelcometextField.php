<?php
namespace Joomla\Plugin\System\Googleauth\Field;

defined('_JEXEC') or die;

use Joomla\CMS\Form\Field\TextareaField;
use Joomla\CMS\Language\Text;
use Joomla\Plugin\System\Googleauth\Service\WelcomeMessages;

final class WelcometextField extends TextareaField
{
    protected $type = 'Welcometext';

    private function isFrontendLanguage(): bool
    {
        return (string) $this->element['welcomelang'] === WelcomeMessages::frontendLanguageCode();
    }

    public function renderField($options = [])
    {
        // Other languages stay in the submitted params without visible labels/editors.
        // Removing them from the form would discard their saved values on a Joomla save.
        return $this->isFrontendLanguage() ? parent::renderField($options) : $this->getInput();
    }

    protected function getInput()
    {
        $language = (string) $this->element['welcomelang'];
        if (!$this->isFrontendLanguage()) {
            $e = static fn ($text) => htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
            return '<input type="hidden" name="' . $e($this->name) . '" id="' . $e($this->id)
                . '" value="' . $e(is_string($this->value) ? $this->value : '') . '">';
        }
        $detailed = (string) $this->element['messagekind'] === 'detailed';
        $this->value = WelcomeMessages::resolve($this->value, $detailed, $language);
        $note = '<p class="small text-muted">'
            . htmlspecialchars(Text::_('PLG_SYSTEM_GOOGLEAUTH_WELCOME_CURRENT_LANGUAGE'), ENT_QUOTES, 'UTF-8') . '</p>';
        // The effective text is a real, editable value, never an empty field or placeholder.
        return $note . parent::getInput();
    }
}
