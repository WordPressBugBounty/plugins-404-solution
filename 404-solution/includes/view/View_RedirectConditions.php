<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

class ABJ404_Solution_View_RedirectConditions extends ABJ404_Solution_ViewComponent {

    /**
     * Render the Conditions section on the Edit Redirect page.
     *
     * Reads the current redirect ID from GET/POST so existing conditions can
     * be pre-populated. New redirects (id = 0) render an empty container.
     *
     * HTML is loaded from includes/html/redirectConditions*.html templates.
     *
     * @return void
     */
    public function echoRedirectConditionsSection(): void {
        $redirectId = ABJ404_Solution_EditScreenRequest::redirectId();

        $existingConditions = ($redirectId > 0) ? $this->redirectsRepository->getRedirectConditions($redirectId) : [];

        $openTpl = $this->loadTemplate('redirectConditionsSectionOpen.html');
        $section = strtr($openTpl, [
            '{section_label}' => esc_html__('Conditions (optional)', '404-solution'),
            '{section_help}'  => esc_html__('This redirect only fires when all conditions are met. Leave empty to always redirect.', '404-solution'),
            '{initial_index}' => (string)max(1, count($existingConditions)),
        ]);

        foreach ($existingConditions as $i => $cond) {
            $section .= $this->renderConditionRow($i, $cond);
        }

        $closeTpl = $this->loadTemplate('redirectConditionsSectionClose.html');
        $section .= strtr($closeTpl, [
            '{add_label}' => esc_html__('+ Add Condition', '404-solution'),
        ]);

        // The sanitizer balances tags in each input. Keep both sets of rows inside their parents.
        $section .= $this->loadTemplate('redirectConditionsRowTemplateOpen.html')
            . $this->renderConditionRow('__IDX__', [])
            . $this->loadTemplate('redirectConditionsRowTemplateClose.html');
        ABJ404_Solution_AdminOutput::emit($section);
    }

    /**
     * Render a single condition row.
     *
     * @param int|string           $index  Row index (used in field names).
     * @param array<string, mixed> $cond   Existing condition data (empty = defaults).
     * @return void
     */
    public function echoConditionRow($index, array $cond): void {
        ABJ404_Solution_AdminOutput::emit($this->renderConditionRow($index, $cond));
    }

    /**
     * @param int|string $index
     * @param array<string, mixed> $cond
     */
    private function renderConditionRow($index, array $cond): string {
        $logic    = isset($cond['logic'])          && is_string($cond['logic'])          ? $cond['logic']          : 'AND';
        $type     = isset($cond['condition_type']) && is_string($cond['condition_type']) ? $cond['condition_type'] : '';
        $operator = isset($cond['operator'])       && is_string($cond['operator'])       ? $cond['operator']       : 'equals';
        $value    = isset($cond['value'])          && is_string($cond['value'])          ? $cond['value']          : '';
        $sortOrder = isset($cond['sort_order'])    && is_scalar($cond['sort_order'])     ? (int)$cond['sort_order'] : (int)$index;

        $namePrefix = 'conditions[' . $index . ']';

        $logicOptions = $this->buildOptions([
            'AND' => __('AND', '404-solution'),
            'OR'  => __('OR', '404-solution'),
        ], $logic);

        $typeOptions = $this->buildOptions([
            'login_status' => __('Login Status', '404-solution'),
            'user_role'    => __('User Role', '404-solution'),
            'referrer'     => __('Referrer URL', '404-solution'),
            'user_agent'   => __('User Agent', '404-solution'),
            'ip_range'     => __('IP Range (CIDR)', '404-solution'),
            'http_header'  => __('HTTP Header', '404-solution'),
        ], $type);

        $operatorOptions = $this->buildOptions([
            'equals'       => __('equals', '404-solution'),
            'not_equals'   => __('not equals', '404-solution'),
            'contains'     => __('contains', '404-solution'),
            'not_contains' => __('does not contain', '404-solution'),
            'regex'        => __('matches regex', '404-solution'),
        ], $operator);

        $rowTpl = $this->loadTemplate('redirectConditionRow.html');
        return strtr($rowTpl, [
            '{index}'            => esc_attr((string)$index),
            '{name_prefix}'      => esc_attr($namePrefix),
            '{logic_aria}'       => esc_attr__('Logic', '404-solution'),
            '{logic_options}'    => $logicOptions,
            '{type_aria}'        => esc_attr__('Condition type', '404-solution'),
            '{type_placeholder}' => esc_html__('Select type', '404-solution'),
            '{type_options}'     => $typeOptions,
            '{operator_aria}'    => esc_attr__('Operator', '404-solution'),
            '{operator_options}' => $operatorOptions,
            '{value}'            => esc_attr($value),
            '{value_placeholder}' => esc_attr__('Value', '404-solution'),
            '{value_aria}'       => esc_attr__('Condition value', '404-solution'),
            '{sort_order}'       => esc_attr((string)$sortOrder),
            '{remove_aria}'      => esc_attr__('Remove condition', '404-solution'),
            '{remove_label}'     => esc_html__('Remove', '404-solution'),
        ]);
    }

    /**
     * Build the inner <option> markup for a <select>.
     *
     * @param array<string, string> $options    value => translated label map.
     * @param string                $selected   Currently selected value.
     * @return string Concatenated <option> HTML.
     */
    private function buildOptions(array $options, string $selected): string {
        $tpl = $this->loadTemplate('redirectConditionOption.html');
        $out = '';
        foreach ($options as $val => $label) {
            $out .= strtr($tpl, [
                '{value}'    => esc_attr((string)$val),
                '{selected}' => ((string)$val === $selected) ? ' selected' : '',
                '{label}'    => esc_html((string)$label),
            ]);
        }
        return $out;
    }

    /**
     * Read an HTML template from includes/html/.
     *
     * @param string $filename Template filename relative to includes/html/.
     * @return string Template contents.
     */
    private function loadTemplate(string $filename): string {
        return ABJ404_Solution_FileSystemService::readFileContents(
            dirname(__DIR__) . '/html/' . $filename
        );
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_View_RedirectConditions::class);
}
