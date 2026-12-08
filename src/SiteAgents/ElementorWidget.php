<?php

namespace WPOS\SiteAgents;

defined('ABSPATH') || exit;

/**
 * Elementor widget: the site agent inline in a page, or a button that opens
 * it. Loaded only from the elementor/widgets/register hook, so Elementor's base
 * class always exists when this file is autoloaded.
 */
class ElementorWidget extends \Elementor\Widget_Base
{
    public function get_name(): string
    {
        return 'wpos_receptionist';
    }

    public function get_title(): string
    {
        return esc_html__('Site Agent', 'ai-agent-for-wpos');
    }

    public function get_icon(): string
    {
        return 'eicon-headphones';
    }

    public function get_categories(): array
    {
        return ['wpos'];
    }

    public function get_keywords(): array
    {
        return ['ai', 'chat', 'receptionist', 'assistant', 'bot', 'support', 'wpos'];
    }

    protected function register_controls(): void
    {
        $this->start_controls_section('content', ['label' => esc_html__('Site Agent', 'ai-agent-for-wpos')]);
        $agents = ['' => esc_html__('The one this page shows', 'ai-agent-for-wpos')];
        foreach (SiteAgents::agents() as $id => $a) {
            $agents[$id] = (string) ($a['appearance']['name'] ?? $id);
        }
        if (count($agents) > 2) {
            $this->add_control('agent', [
                'label'   => esc_html__('Assistant', 'ai-agent-for-wpos'),
                'type'    => \Elementor\Controls_Manager::SELECT,
                'default' => '',
                'options' => $agents,
            ]);
        }
        $exps = ['' => esc_html__('Plain chat', 'ai-agent-for-wpos')];
        foreach (Experiences::all() as $e) {
            $exps[$e['id']] = $e['name'];
        }
        if (count($exps) > 1) {
            $this->add_control('experience', [
                'label'   => esc_html__('Experience', 'ai-agent-for-wpos'),
                'type'    => \Elementor\Controls_Manager::SELECT,
                'default' => '',
                'options' => $exps,
            ]);
        }
        $this->add_control('mode', [
            'label'   => esc_html__('Show as', 'ai-agent-for-wpos'),
            'type'    => \Elementor\Controls_Manager::SELECT,
            'default' => 'inline',
            'options' => [
                'inline' => esc_html__('Chat in the page', 'ai-agent-for-wpos'),
                'button' => esc_html__('Button that opens the chat', 'ai-agent-for-wpos'),
            ],
        ]);
        $this->add_control('height', [
            'label'      => esc_html__('Height', 'ai-agent-for-wpos'),
            'type'       => \Elementor\Controls_Manager::SLIDER,
            'size_units' => ['px'],
            'range'      => ['px' => ['min' => 360, 'max' => 900, 'step' => 10]],
            'default'    => ['unit' => 'px', 'size' => 520],
            'condition'  => ['mode' => 'inline'],
        ]);
        $this->add_control('label', [
            'label'     => esc_html__('Button text', 'ai-agent-for-wpos'),
            'type'      => \Elementor\Controls_Manager::TEXT,
            'default'   => esc_html__('Chat with us', 'ai-agent-for-wpos'),
            'condition' => ['mode' => 'button'],
        ]);
        $this->add_control('note', [
            'type'            => \Elementor\Controls_Manager::RAW_HTML,
            'raw'             => esc_html__('Name, colours, behaviour and AI provider are set in WPOS AI → Site Agents, or just ask WPOS.', 'ai-agent-for-wpos'),
            'content_classes' => 'elementor-descriptor',
        ]);
        $this->end_controls_section();

        $this->start_controls_section('button_style', [
            'label'     => esc_html__('Button', 'ai-agent-for-wpos'),
            'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
            'condition' => ['mode' => 'button'],
        ]);
        $this->add_group_control(\Elementor\Group_Control_Typography::get_type(), ['name' => 'typography', 'selector' => '{{WRAPPER}} .wpos-agent-open']);
        $this->add_control('text_color', ['label' => esc_html__('Text colour', 'ai-agent-for-wpos'), 'type' => \Elementor\Controls_Manager::COLOR, 'selectors' => ['{{WRAPPER}} .wpos-agent-open' => 'color: {{VALUE}};']]);
        $this->add_control('bg_color', ['label' => esc_html__('Background', 'ai-agent-for-wpos'), 'type' => \Elementor\Controls_Manager::COLOR, 'selectors' => ['{{WRAPPER}} .wpos-agent-open' => 'background-color: {{VALUE}}; border-color: {{VALUE}};']]);
        $this->add_responsive_control('padding', ['label' => esc_html__('Padding', 'ai-agent-for-wpos'), 'type' => \Elementor\Controls_Manager::DIMENSIONS, 'size_units' => ['px', 'em'], 'selectors' => ['{{WRAPPER}} .wpos-agent-open' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};']]);
        $this->add_control('radius', ['label' => esc_html__('Corner radius', 'ai-agent-for-wpos'), 'type' => \Elementor\Controls_Manager::SLIDER, 'range' => ['px' => ['min' => 0, 'max' => 40]], 'selectors' => ['{{WRAPPER}} .wpos-agent-open' => 'border-radius: {{SIZE}}px;']]);
        $this->end_controls_section();
    }

    protected function render(): void
    {
        $s = $this->get_settings_for_display();
        $editor = \Elementor\Plugin::$instance->editor->is_edit_mode() || \Elementor\Plugin::$instance->preview->is_preview_mode();
        $html = Embed::markup([
            'mode'   => $s['mode'] ?? 'inline',
            'height' => $s['height']['size'] ?? 520,
            'label'  => $s['label'] ?? '',
            'agent'  => $s['agent'] ?? '',
            'experience' => $s['experience'] ?? '',
        ], $editor);
        echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Embed::markup() escapes every attribute and text node it builds.
    }
}
