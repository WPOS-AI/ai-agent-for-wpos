<?php
/**
 * Widget Seeder - Pre-built widget templates
 *
 * @package WPOS
 */

namespace WPOS\Database;

defined('ABSPATH') || exit;

/**
 * Seeds the database with popular pre-built widgets
 */
class WidgetSeeder {

    private WidgetRepository $repository;

    public function __construct(WidgetRepository $repository) {
        $this->repository = $repository;
    }

    /**
     * Seed all widgets
     */
    public function seed(): array {
        $results = [];
        foreach ($this->getWidgets() as $widget) {
            if (!$this->repository->nameExists($widget['name'])) {
                $id = $this->repository->create($widget);
                $results[$widget['name']] = $id ? 'created' : 'failed';
            } else {
                $results[$widget['name']] = 'exists';
            }
        }
        return $results;
    }

    /**
     * Get all widget definitions
     */
    public function getWidgets(): array {
        return [
            $this->postsGrid(),
            $this->teamMembers(),
            $this->testimonials(),
            $this->pricingTable(),
            $this->faqAccordion(),
            $this->ctaBanner(),
            $this->iconBox(),
            $this->logoCarousel(),
            $this->contactInfo(),
            $this->socialIcons(),
        ];
    }

    /**
     * Posts Grid Widget
     */
    private function postsGrid(): array {
        return [
            'name' => 'posts_grid',
            'title' => 'Posts Grid',
            'icon' => 'eicon-posts-grid',
            'templates' => [
                'html' => '<div class="ewb-posts-grid">
{% for item in items %}
<article class="ewb-post-card">
    {% if item.image %}
    <a href="{{ item.url }}" class="ewb-post-image">
        <img src="{{ item.image_medium }}" alt="{{ item.title }}">
    </a>
    {% endif %}
    <div class="ewb-post-content">
        {% if settings.show_category and item.categories|length %}
        <span class="ewb-post-category">{{ item.categories[0].name }}</span>
        {% endif %}
        <h3 class="ewb-post-title"><a href="{{ item.url }}">{{ item.title }}</a></h3>
        {% if settings.show_excerpt %}
        <p class="ewb-post-excerpt">{{ item.excerpt|striptags|slice(0, settings.excerpt_length) }}</p>
        {% endif %}
        {% if settings.show_meta %}
        <div class="ewb-post-meta">
            <span class="ewb-post-date">{{ item.date_formatted }}</span>
            <span class="ewb-post-author">{{ item.author_name }}</span>
        </div>
        {% endif %}
        {% if settings.show_button %}
        <a href="{{ item.url }}" class="ewb-post-button">{{ settings.button_text }}</a>
        {% endif %}
    </div>
</article>
{% endfor %}
</div>',
                'css' => '#{{ uc_id }} .ewb-posts-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:24px}
#{{ uc_id }} .ewb-post-card{background:#fff;border-radius:8px;overflow:hidden;box-shadow:0 2px 8px rgba(0,0,0,.08);transition:transform .2s,box-shadow .2s}
#{{ uc_id }} .ewb-post-card:hover{transform:translateY(-4px);box-shadow:0 8px 24px rgba(0,0,0,.12)}
#{{ uc_id }} .ewb-post-image{display:block;aspect-ratio:16/10;overflow:hidden}
#{{ uc_id }} .ewb-post-image img{width:100%;height:100%;object-fit:cover;transition:transform .3s}
#{{ uc_id }} .ewb-post-card:hover .ewb-post-image img{transform:scale(1.05)}
#{{ uc_id }} .ewb-post-content{padding:20px}
#{{ uc_id }} .ewb-post-category{display:inline-block;padding:4px 10px;background:#f0f0f0;border-radius:4px;font-size:11px;text-transform:uppercase;margin-bottom:10px}
#{{ uc_id }} .ewb-post-title{font-size:18px;margin:0 0 10px;line-height:1.4}
#{{ uc_id }} .ewb-post-title a{color:inherit;text-decoration:none}
#{{ uc_id }} .ewb-post-title a:hover{color:#2271b1}
#{{ uc_id }} .ewb-post-excerpt{color:#666;font-size:14px;line-height:1.6;margin:0 0 15px}
#{{ uc_id }} .ewb-post-meta{font-size:12px;color:#999}
#{{ uc_id }} .ewb-post-meta span{margin-right:15px}
#{{ uc_id }} .ewb-post-button{display:inline-block;padding:8px 16px;background:#2271b1;color:#fff;text-decoration:none;border-radius:4px;font-size:13px;margin-top:12px}
#{{ uc_id }} .ewb-post-button:hover{background:#135e96;color:#fff}',
                'js' => '',
            ],
            'config' => [
                'controls' => [
                    ['type' => 'section', 'name' => 'content', 'label' => 'Content', 'tab' => 'content', 'controls' => [
                        ['type' => 'switcher', 'name' => 'show_category', 'label' => 'Show Category', 'default' => 'yes', 'return_value' => 'yes'],
                        ['type' => 'switcher', 'name' => 'show_excerpt', 'label' => 'Show Excerpt', 'default' => 'yes', 'return_value' => 'yes'],
                        ['type' => 'number', 'name' => 'excerpt_length', 'label' => 'Excerpt Length', 'default' => 120, 'min' => 50, 'max' => 300],
                        ['type' => 'switcher', 'name' => 'show_meta', 'label' => 'Show Meta', 'default' => 'yes', 'return_value' => 'yes'],
                        ['type' => 'switcher', 'name' => 'show_button', 'label' => 'Show Read More', 'default' => '', 'return_value' => 'yes'],
                        ['type' => 'text', 'name' => 'button_text', 'label' => 'Button Text', 'default' => 'Read More'],
                    ]],
                ],
                'data_source' => ['type' => 'posts', 'config' => ['post_type' => 'post', 'posts_per_page' => 6]],
            ],
            'is_active' => 1,
        ];
    }

    /**
     * Team Members Widget
     */
    private function teamMembers(): array {
        return [
            'name' => 'team_members',
            'title' => 'Team Members',
            'icon' => 'eicon-person',
            'templates' => [
                'html' => '<div class="ewb-team-grid">
{% for member in settings.members %}
<div class="ewb-team-card">
    <div class="ewb-team-image">
        {% if member.image.url %}<img src="{{ member.image.url }}" alt="{{ member.name }}">{% endif %}
        {% if member.social_links %}
        <div class="ewb-team-social">
            {% for link in member.social_links %}
            <a href="{{ link.url }}" target="_blank"><i class="{{ link.icon }}"></i></a>
            {% endfor %}
        </div>
        {% endif %}
    </div>
    <div class="ewb-team-info">
        <h4 class="ewb-team-name">{{ member.name }}</h4>
        <span class="ewb-team-role">{{ member.role }}</span>
        {% if member.bio %}
        <p class="ewb-team-bio">{{ member.bio }}</p>
        {% endif %}
    </div>
</div>
{% endfor %}
</div>',
                'css' => '#{{ uc_id }} .ewb-team-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(250px,1fr));gap:30px}
#{{ uc_id }} .ewb-team-card{text-align:center;background:#fff;border-radius:12px;overflow:hidden;box-shadow:0 4px 15px rgba(0,0,0,.08)}
#{{ uc_id }} .ewb-team-image{position:relative;overflow:hidden}
#{{ uc_id }} .ewb-team-image img{width:100%;aspect-ratio:1;object-fit:cover;transition:transform .3s}
#{{ uc_id }} .ewb-team-card:hover .ewb-team-image img{transform:scale(1.05)}
#{{ uc_id }} .ewb-team-social{position:absolute;bottom:0;left:0;right:0;padding:15px;background:linear-gradient(transparent,rgba(0,0,0,.7));display:flex;justify-content:center;gap:12px;opacity:0;transition:opacity .3s}
#{{ uc_id }} .ewb-team-card:hover .ewb-team-social{opacity:1}
#{{ uc_id }} .ewb-team-social a{width:36px;height:36px;display:flex;align-items:center;justify-content:center;background:#fff;border-radius:50%;color:#333;transition:background .2s,color .2s}
#{{ uc_id }} .ewb-team-social a:hover{background:#2271b1;color:#fff}
#{{ uc_id }} .ewb-team-info{padding:20px}
#{{ uc_id }} .ewb-team-name{font-size:18px;margin:0 0 5px}
#{{ uc_id }} .ewb-team-role{color:#2271b1;font-size:14px}
#{{ uc_id }} .ewb-team-bio{color:#666;font-size:14px;margin:12px 0 0;line-height:1.5}',
                'js' => '',
            ],
            'config' => [
                'controls' => [
                    ['type' => 'section', 'name' => 'members', 'label' => 'Team Members', 'tab' => 'content', 'controls' => [
                        ['type' => 'repeater', 'name' => 'members', 'label' => 'Members', 'title_field' => '{{{ name }}}', 'default' => [
                                ['name' => 'John Doe', 'role' => 'Founder and CEO', 'bio' => 'Twenty years building products people love.'],
                                ['name' => 'Jane Smith', 'role' => 'Lead Developer', 'bio' => 'Turns coffee and sketches into fast, tidy code.'],
                            ], 'fields' => [
                            ['type' => 'text', 'name' => 'name', 'label' => 'Name', 'default' => 'John Doe'],
                            ['type' => 'text', 'name' => 'role', 'label' => 'Role', 'default' => 'Developer'],
                            ['type' => 'image', 'name' => 'image', 'label' => 'Photo'],
                            ['type' => 'textarea', 'name' => 'bio', 'label' => 'Bio'],
                        ]],
                    ]],
                ],
                'data_source' => null,
            ],
            'is_active' => 1,
        ];
    }

    /**
     * Testimonials Widget
     */
    private function testimonials(): array {
        return [
            'name' => 'testimonials',
            'title' => 'Testimonials',
            'icon' => 'eicon-testimonial',
            'templates' => [
                'html' => '<div class="ewb-testimonials">
{% for item in settings.testimonials %}
<div class="ewb-testimonial-card">
    <div class="ewb-testimonial-quote">
        <svg width="32" height="32" viewBox="0 0 24 24" fill="currentColor"><path d="M6 17h3l2-4V7H5v6h3l-2 4zm8 0h3l2-4V7h-6v6h3l-2 4z"/></svg>
    </div>
    <p class="ewb-testimonial-text">{{ item.content }}</p>
    <div class="ewb-testimonial-author">
        {% if item.image.url %}
        <img src="{{ item.image.url }}" alt="{{ item.name }}" class="ewb-testimonial-avatar">
        {% endif %}
        <div>
            <strong class="ewb-testimonial-name">{{ item.name }}</strong>
            {% if item.title %}<span class="ewb-testimonial-title">{{ item.title }}</span>{% endif %}
        </div>
    </div>
    {% if item.rating %}
    <div class="ewb-testimonial-rating">
        {% for i in 1..5 %}<span class="star {{ i <= item.rating ? \'filled\' : \'\' }}">★</span>{% endfor %}
    </div>
    {% endif %}
</div>
{% endfor %}
</div>',
                'css' => '#{{ uc_id }} .ewb-testimonials{display:grid;grid-template-columns:repeat(auto-fill,minmax(320px,1fr));gap:24px}
#{{ uc_id }} .ewb-testimonial-card{background:#fff;border-radius:12px;padding:30px;box-shadow:0 4px 20px rgba(0,0,0,.06);position:relative}
#{{ uc_id }} .ewb-testimonial-quote{color:#e0e0e0;margin-bottom:15px}
#{{ uc_id }} .ewb-testimonial-text{font-size:16px;line-height:1.7;color:#444;margin:0 0 20px;font-style:italic}
#{{ uc_id }} .ewb-testimonial-author{display:flex;align-items:center;gap:12px}
#{{ uc_id }} .ewb-testimonial-avatar{width:50px;height:50px;border-radius:50%;object-fit:cover}
#{{ uc_id }} .ewb-testimonial-name{display:block;font-size:15px}
#{{ uc_id }} .ewb-testimonial-title{font-size:13px;color:#888}
#{{ uc_id }} .ewb-testimonial-rating{margin-top:15px}
#{{ uc_id }} .ewb-testimonial-rating .star{color:#ddd;font-size:16px}
#{{ uc_id }} .ewb-testimonial-rating .star.filled{color:#ffc107}',
                'js' => '',
            ],
            'config' => [
                'controls' => [
                    ['type' => 'section', 'name' => 'testimonials', 'label' => 'Testimonials', 'tab' => 'content', 'controls' => [
                        ['type' => 'repeater', 'name' => 'testimonials', 'label' => 'Items', 'title_field' => '{{{ name }}}', 'default' => [
                                ['content' => 'Great service and support!', 'name' => 'Jane Smith', 'title' => 'Acme Inc.', 'rating' => '5'],
                                ['content' => 'It saved us weeks of work.', 'name' => 'Sam Lee', 'title' => 'Northwind', 'rating' => '4'],
                            ], 'fields' => [
                            ['type' => 'textarea', 'name' => 'content', 'label' => 'Testimonial', 'default' => 'Great service and support!'],
                            ['type' => 'text', 'name' => 'name', 'label' => 'Name', 'default' => 'Jane Smith'],
                            ['type' => 'text', 'name' => 'title', 'label' => 'Title/Company'],
                            ['type' => 'image', 'name' => 'image', 'label' => 'Photo'],
                            ['type' => 'select', 'name' => 'rating', 'label' => 'Rating', 'options' => ['' => 'None', '5' => '5 Stars', '4' => '4 Stars', '3' => '3 Stars']],
                        ]],
                    ]],
                ],
                'data_source' => null,
            ],
            'is_active' => 1,
        ];
    }

    /**
     * Pricing Table Widget
     */
    private function pricingTable(): array {
        return [
            'name' => 'pricing_table',
            'title' => 'Pricing Table',
            'icon' => 'eicon-price-table',
            'templates' => [
                'html' => '<div class="ewb-pricing-grid">
{% for plan in settings.plans %}
<div class="ewb-pricing-card {{ plan.featured ? \'featured\' : \'\' }}">
    {% if plan.badge %}<span class="ewb-pricing-badge">{{ plan.badge }}</span>{% endif %}
    <h3 class="ewb-pricing-name">{{ plan.name }}</h3>
    <div class="ewb-pricing-price">
        <span class="currency">{{ settings.currency }}</span>
        <span class="amount">{{ plan.price }}</span>
        <span class="period">/{{ plan.period|default(\'mo\') }}</span>
    </div>
    {% if plan.description %}<p class="ewb-pricing-desc">{{ plan.description }}</p>{% endif %}
    <ul class="ewb-pricing-features">
        {% for feature in plan.features_text|split("\n") %}
        {% if feature|trim %}<li><svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg> {{ feature|trim }}</li>{% endif %}
        {% endfor %}
    </ul>
    <a href="{{ plan.button_url|default(\'#\') }}" class="ewb-pricing-button">{{ plan.button_text|default(\'Get Started\') }}</a>
</div>
{% endfor %}
</div>',
                'css' => '#{{ uc_id }} .ewb-pricing-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:24px;align-items:start}
#{{ uc_id }} .ewb-pricing-card{background:#fff;border-radius:12px;padding:32px;text-align:center;box-shadow:0 4px 20px rgba(0,0,0,.06);position:relative;transition:transform .2s}
#{{ uc_id }} .ewb-pricing-card:hover{transform:translateY(-5px)}
#{{ uc_id }} .ewb-pricing-card.featured{border:2px solid #2271b1;transform:scale(1.02)}
#{{ uc_id }} .ewb-pricing-badge{position:absolute;top:-12px;left:50%;transform:translateX(-50%);background:#2271b1;color:#fff;padding:4px 16px;border-radius:20px;font-size:12px;font-weight:600}
#{{ uc_id }} .ewb-pricing-name{font-size:20px;margin:0 0 20px;color:#333}
#{{ uc_id }} .ewb-pricing-price{margin-bottom:20px}
#{{ uc_id }} .ewb-pricing-price .currency{font-size:20px;vertical-align:top}
#{{ uc_id }} .ewb-pricing-price .amount{font-size:48px;font-weight:700;color:#2271b1}
#{{ uc_id }} .ewb-pricing-price .period{color:#888;font-size:14px}
#{{ uc_id }} .ewb-pricing-desc{color:#666;font-size:14px;margin-bottom:24px}
#{{ uc_id }} .ewb-pricing-features{list-style:none;padding:0;margin:0 0 24px;text-align:left}
#{{ uc_id }} .ewb-pricing-features li{padding:10px 0;border-bottom:1px solid #f0f0f0;display:flex;align-items:center;gap:10px;font-size:14px;color:#555}
#{{ uc_id }} .ewb-pricing-features svg{color:#2271b1;flex-shrink:0}
#{{ uc_id }} .ewb-pricing-button{display:block;padding:14px 24px;background:#2271b1;color:#fff;text-decoration:none;border-radius:8px;font-weight:600;transition:background .2s}
#{{ uc_id }} .ewb-pricing-button:hover{background:#135e96;color:#fff}
#{{ uc_id }} .ewb-pricing-card.featured .ewb-pricing-button{background:#1a5a96}',
                'js' => '',
            ],
            'config' => [
                'controls' => [
                    ['type' => 'section', 'name' => 'pricing', 'label' => 'Pricing', 'tab' => 'content', 'controls' => [
                        ['type' => 'text', 'name' => 'currency', 'label' => 'Currency Symbol', 'default' => '$'],
                        ['type' => 'repeater', 'name' => 'plans', 'label' => 'Plans', 'title_field' => '{{{ name }}}', 'default' => [
                                ['name' => 'Basic', 'price' => '29', 'period' => 'mo', 'description' => 'For individuals.', 'features_text' => "1 site\nEmail support", 'button_text' => 'Get Started'],
                                ['name' => 'Pro', 'price' => '79', 'period' => 'mo', 'description' => 'For growing teams.', 'features_text' => "10 sites\nPriority support\nAnalytics", 'button_text' => 'Get Started', 'featured' => 'yes', 'badge' => 'Popular'],
                            ], 'fields' => [
                            ['type' => 'text', 'name' => 'name', 'label' => 'Plan Name', 'default' => 'Basic'],
                            ['type' => 'text', 'name' => 'price', 'label' => 'Price', 'default' => '29'],
                            ['type' => 'text', 'name' => 'period', 'label' => 'Period', 'default' => 'mo'],
                            ['type' => 'textarea', 'name' => 'description', 'label' => 'Description'],
                            ['type' => 'textarea', 'name' => 'features_text', 'label' => 'Features (one per line)'],
                            ['type' => 'text', 'name' => 'button_text', 'label' => 'Button Text', 'default' => 'Get Started'],
                            ['type' => 'url', 'name' => 'button_url', 'label' => 'Button URL'],
                            ['type' => 'switcher', 'name' => 'featured', 'label' => 'Featured', 'return_value' => 'yes'],
                            ['type' => 'text', 'name' => 'badge', 'label' => 'Badge Text'],
                        ]],
                    ]],
                ],
                'data_source' => null,
            ],
            'is_active' => 1,
        ];
    }

    /**
     * FAQ Accordion Widget
     */
    private function faqAccordion(): array {
        return [
            'name' => 'faq_accordion',
            'title' => 'FAQ Accordion',
            'icon' => 'eicon-accordion',
            'templates' => [
                'html' => '<div class="ewb-faq">
{% for item in settings.faqs %}
<div class="ewb-faq-item">
    <button class="ewb-faq-question" aria-expanded="false">
        <span>{{ item.question }}</span>
        <svg class="ewb-faq-icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9l6 6 6-6"/></svg>
    </button>
    <div class="ewb-faq-answer">
        <div class="ewb-faq-content">{{ item.answer }}</div>
    </div>
</div>
{% endfor %}
</div>',
                'css' => '#{{ uc_id }} .ewb-faq{max-width:800px}
#{{ uc_id }} .ewb-faq-item{border:1px solid #e5e5e5;border-radius:8px;margin-bottom:12px;overflow:hidden}
#{{ uc_id }} .ewb-faq-question{width:100%;display:flex;align-items:center;justify-content:space-between;padding:18px 20px;background:#fff;color:inherit;font-family:inherit;border:none;cursor:pointer;font-size:16px;font-weight:500;text-align:left;transition:background .2s}
#{{ uc_id }} .ewb-faq-question:hover{background:#f8f8f8}
#{{ uc_id }} .ewb-faq-icon{transition:transform .3s;flex-shrink:0;margin-left:15px}
#{{ uc_id }} .ewb-faq-item.active .ewb-faq-icon{transform:rotate(180deg)}
#{{ uc_id }} .ewb-faq-answer{max-height:0;overflow:hidden;transition:max-height .3s ease}
#{{ uc_id }} .ewb-faq-item.active .ewb-faq-answer{max-height:500px}
#{{ uc_id }} .ewb-faq-content{padding:0 20px 20px;color:#666;line-height:1.7}',
                'js' => 'widget.querySelectorAll(".ewb-faq-question").forEach(function(btn){btn.addEventListener("click",function(){var item=this.closest(".ewb-faq-item");var wasActive=item.classList.contains("active");widget.querySelectorAll(".ewb-faq-item").forEach(function(i){i.classList.remove("active")});if(!wasActive)item.classList.add("active");this.setAttribute("aria-expanded",item.classList.contains("active"))})});',
            ],
            'config' => [
                'controls' => [
                    ['type' => 'section', 'name' => 'faqs', 'label' => 'FAQ Items', 'tab' => 'content', 'controls' => [
                        ['type' => 'repeater', 'name' => 'faqs', 'label' => 'FAQs', 'title_field' => '{{{ question }}}', 'default' => [
                                ['question' => 'What is your refund policy?', 'answer' => 'We offer a 30-day money-back guarantee.'],
                                ['question' => 'Can I change plans later?', 'answer' => 'Yes, upgrade or downgrade at any time.'],
                            ], 'fields' => [
                            ['type' => 'text', 'name' => 'question', 'label' => 'Question', 'default' => 'What is your refund policy?'],
                            ['type' => 'wysiwyg', 'name' => 'answer', 'label' => 'Answer', 'default' => 'We offer a 30-day money-back guarantee.'],
                        ]],
                    ]],
                ],
                'data_source' => null,
            ],
            'is_active' => 1,
        ];
    }

    /**
     * CTA Banner Widget
     */
    private function ctaBanner(): array {
        return [
            'name' => 'cta_banner',
            'title' => 'CTA Banner',
            'icon' => 'eicon-call-to-action',
            'templates' => [
                'html' => '<div class="ewb-cta" style="background-color:{{ settings.bg_color }};{% if settings.bg_image.url %}background-image:url({{ settings.bg_image.url }});{% endif %}">
    <div class="ewb-cta-overlay" style="background:{{ settings.overlay_color }};opacity:{{ settings.overlay_opacity.size / 100 }}"></div>
    <div class="ewb-cta-content">
        {% if settings.subtitle %}<span class="ewb-cta-subtitle">{{ settings.subtitle }}</span>{% endif %}
        <h2 class="ewb-cta-title">{{ settings.title }}</h2>
        {% if settings.description %}<p class="ewb-cta-desc">{{ settings.description }}</p>{% endif %}
        <div class="ewb-cta-buttons">
            {% if settings.button_text %}<a href="{{ settings.button_url.url|default(\'#\') }}" class="ewb-cta-btn primary">{{ settings.button_text }}</a>{% endif %}
            {% if settings.button2_text %}<a href="{{ settings.button2_url.url|default(\'#\') }}" class="ewb-cta-btn secondary">{{ settings.button2_text }}</a>{% endif %}
        </div>
    </div>
</div>',
                'css' => '#{{ uc_id }} .ewb-cta{position:relative;padding:60px 40px;text-align:center;border-radius:12px;overflow:hidden;background-size:cover;background-position:center}
#{{ uc_id }} .ewb-cta-overlay{position:absolute;inset:0;pointer-events:none}
#{{ uc_id }} .ewb-cta-content{position:relative;z-index:1;max-width:700px;margin:0 auto}
#{{ uc_id }} .ewb-cta-subtitle{display:inline-block;padding:6px 16px;background:rgba(255,255,255,.2);border-radius:20px;font-size:13px;color:#fff;margin-bottom:16px}
#{{ uc_id }} .ewb-cta-title{font-size:36px;color:#fff;margin:0 0 16px;line-height:1.3}
#{{ uc_id }} .ewb-cta-desc{font-size:18px;color:rgba(255,255,255,.9);margin:0 0 30px;line-height:1.6}
#{{ uc_id }} .ewb-cta-buttons{display:flex;gap:16px;justify-content:center;flex-wrap:wrap}
#{{ uc_id }} .ewb-cta-btn{display:inline-block;padding:14px 32px;border-radius:8px;font-weight:600;text-decoration:none;transition:transform .2s,box-shadow .2s}
#{{ uc_id }} .ewb-cta-btn:hover{transform:translateY(-2px)}
#{{ uc_id }} .ewb-cta-btn.primary{background:#fff;color:#2271b1}
#{{ uc_id }} .ewb-cta-btn.secondary{background:transparent;color:#fff;border:2px solid rgba(255,255,255,.5)}
#{{ uc_id }} .ewb-cta-btn.secondary:hover{border-color:#fff}',
                'js' => '',
            ],
            'config' => [
                'controls' => [
                    ['type' => 'section', 'name' => 'content', 'label' => 'Content', 'tab' => 'content', 'controls' => [
                        ['type' => 'text', 'name' => 'subtitle', 'label' => 'Subtitle'],
                        ['type' => 'text', 'name' => 'title', 'label' => 'Title', 'default' => 'Ready to Get Started?'],
                        ['type' => 'textarea', 'name' => 'description', 'label' => 'Description'],
                        ['type' => 'text', 'name' => 'button_text', 'label' => 'Button Text', 'default' => 'Get Started'],
                        ['type' => 'url', 'name' => 'button_url', 'label' => 'Button URL'],
                        ['type' => 'text', 'name' => 'button2_text', 'label' => 'Button 2 Text'],
                        ['type' => 'url', 'name' => 'button2_url', 'label' => 'Button 2 URL'],
                    ]],
                    ['type' => 'section', 'name' => 'style', 'label' => 'Style', 'tab' => 'style', 'controls' => [
                        ['type' => 'color', 'name' => 'bg_color', 'label' => 'Background Color', 'default' => '#2271b1'],
                        ['type' => 'image', 'name' => 'bg_image', 'label' => 'Background Image'],
                        ['type' => 'color', 'name' => 'overlay_color', 'label' => 'Overlay Color', 'default' => '#000000'],
                        ['type' => 'slider', 'name' => 'overlay_opacity', 'label' => 'Overlay Opacity', 'default' => ['size' => 30], 'min' => 0, 'max' => 100],
                    ]],
                ],
                'data_source' => null,
            ],
            'is_active' => 1,
        ];
    }

    /**
     * Icon Box Widget
     */
    private function iconBox(): array {
        return [
            'name' => 'icon_box',
            'title' => 'Icon Box',
            'icon' => 'eicon-icon-box',
            'templates' => [
                'html' => '<div class="ewb-icon-box {{ settings.layout }}">
    <div class="ewb-icon-box-icon" style="background:{{ settings.icon_bg_color }};color:{{ settings.icon_color }}">
        <i class="{{ settings.icon.value }}"></i>
    </div>
    <div class="ewb-icon-box-content">
        <h4 class="ewb-icon-box-title">{{ settings.title }}</h4>
        {% if settings.description %}<p class="ewb-icon-box-desc">{{ settings.description }}</p>{% endif %}
        {% if settings.link_text %}<a href="{{ settings.link_url.url|default(\'#\') }}" class="ewb-icon-box-link">{{ settings.link_text }} →</a>{% endif %}
    </div>
</div>',
                'css' => '#{{ uc_id }} .ewb-icon-box{text-align:center;padding:30px}
#{{ uc_id }} .ewb-icon-box.left{text-align:left;display:flex;gap:20px}
#{{ uc_id }} .ewb-icon-box-icon{width:70px;height:70px;display:flex;align-items:center;justify-content:center;border-radius:16px;font-size:28px;margin:0 auto 20px;flex-shrink:0}
#{{ uc_id }} .ewb-icon-box.left .ewb-icon-box-icon{margin:0}
#{{ uc_id }} .ewb-icon-box-title{font-size:20px;margin:0 0 10px}
#{{ uc_id }} .ewb-icon-box-desc{color:#666;font-size:15px;line-height:1.6;margin:0}
#{{ uc_id }} .ewb-icon-box-link{display:inline-block;margin-top:15px;color:#2271b1;text-decoration:none;font-weight:500}
#{{ uc_id }} .ewb-icon-box-link:hover{text-decoration:underline}',
                'js' => '',
            ],
            'config' => [
                'controls' => [
                    ['type' => 'section', 'name' => 'content', 'label' => 'Content', 'tab' => 'content', 'controls' => [
                        ['type' => 'icon', 'name' => 'icon', 'label' => 'Icon', 'default' => ['value' => 'fas fa-star']],
                        ['type' => 'text', 'name' => 'title', 'label' => 'Title', 'default' => 'Feature Title'],
                        ['type' => 'textarea', 'name' => 'description', 'label' => 'Description', 'default' => 'Description text goes here.'],
                        ['type' => 'text', 'name' => 'link_text', 'label' => 'Link Text'],
                        ['type' => 'url', 'name' => 'link_url', 'label' => 'Link URL'],
                    ]],
                    ['type' => 'section', 'name' => 'style', 'label' => 'Style', 'tab' => 'style', 'controls' => [
                        ['type' => 'select', 'name' => 'layout', 'label' => 'Layout', 'options' => ['center' => 'Center', 'left' => 'Left'], 'default' => 'center'],
                        ['type' => 'color', 'name' => 'icon_color', 'label' => 'Icon Color', 'default' => '#2271b1'],
                        ['type' => 'color', 'name' => 'icon_bg_color', 'label' => 'Icon Background', 'default' => '#e8f4fc'],
                    ]],
                ],
                'data_source' => null,
            ],
            'is_active' => 1,
        ];
    }

    /**
     * Logo Carousel Widget
     */
    private function logoCarousel(): array {
        return [
            'name' => 'logo_carousel',
            'title' => 'Logo Carousel',
            'icon' => 'eicon-carousel',
            'templates' => [
                'html' => '<div class="ewb-logos">
    <div class="ewb-logos-track">
        {% for logo in settings.logos %}
        <div class="ewb-logo-item">
            {% if logo.url.url %}<a href="{{ logo.url.url }}" target="_blank">{% endif %}
            {% if logo.image.url %}<img src="{{ logo.image.url }}" alt="{{ logo.name }}">{% else %}<span class="ewb-logo-name">{{ logo.name }}</span>{% endif %}
            {% if logo.url.url %}</a>{% endif %}
        </div>
        {% endfor %}
    </div>
</div>',
                'css' => '#{{ uc_id }} .ewb-logos{overflow:hidden;padding:20px 0}
#{{ uc_id }} .ewb-logos-track{display:flex;gap:40px;align-items:center;flex-wrap:wrap;justify-content:center}
#{{ uc_id }} .ewb-logo-item{flex:0 0 auto}
#{{ uc_id }} .ewb-logo-item img{max-height:60px;max-width:150px;object-fit:contain;filter:grayscale(100%);opacity:.6;transition:filter .3s,opacity .3s}
#{{ uc_id }} .ewb-logo-item:hover img{filter:grayscale(0);opacity:1}',
                'js' => '',
            ],
            'config' => [
                'controls' => [
                    ['type' => 'section', 'name' => 'logos', 'label' => 'Logos', 'tab' => 'content', 'controls' => [
                        ['type' => 'repeater', 'name' => 'logos', 'label' => 'Logos', 'title_field' => '{{{ name }}}', 'default' => [
                                ['name' => 'Acme'], ['name' => 'Globex'], ['name' => 'Initech'],
                            ], 'fields' => [
                            ['type' => 'image', 'name' => 'image', 'label' => 'Logo'],
                            ['type' => 'text', 'name' => 'name', 'label' => 'Company Name'],
                            ['type' => 'url', 'name' => 'url', 'label' => 'Link'],
                        ]],
                    ]],
                ],
                'data_source' => null,
            ],
            'is_active' => 1,
        ];
    }

    /**
     * Contact Info Widget
     */
    private function contactInfo(): array {
        return [
            'name' => 'contact_info',
            'title' => 'Contact Info',
            'icon' => 'eicon-map-pin',
            'templates' => [
                'html' => '<div class="ewb-contact-info {{ settings.layout }}">
    {% if settings.address %}
    <div class="ewb-contact-item">
        <div class="ewb-contact-icon"><i class="fas fa-map-marker-alt"></i></div>
        <div class="ewb-contact-text">
            <strong>{{ settings.address_label|default(\'Address\') }}</strong>
            <span>{{ settings.address }}</span>
        </div>
    </div>
    {% endif %}
    {% if settings.phone %}
    <div class="ewb-contact-item">
        <div class="ewb-contact-icon"><i class="fas fa-phone"></i></div>
        <div class="ewb-contact-text">
            <strong>{{ settings.phone_label|default(\'Phone\') }}</strong>
            <a href="tel:{{ settings.phone|replace({\' \': \'\', \'-\': \'\'}) }}">{{ settings.phone }}</a>
        </div>
    </div>
    {% endif %}
    {% if settings.email %}
    <div class="ewb-contact-item">
        <div class="ewb-contact-icon"><i class="fas fa-envelope"></i></div>
        <div class="ewb-contact-text">
            <strong>{{ settings.email_label|default(\'Email\') }}</strong>
            <a href="mailto:{{ settings.email }}">{{ settings.email }}</a>
        </div>
    </div>
    {% endif %}
    {% if settings.hours %}
    <div class="ewb-contact-item">
        <div class="ewb-contact-icon"><i class="fas fa-clock"></i></div>
        <div class="ewb-contact-text">
            <strong>{{ settings.hours_label|default(\'Hours\') }}</strong>
            <span>{{ settings.hours|nl2br }}</span>
        </div>
    </div>
    {% endif %}
</div>',
                'css' => '#{{ uc_id }} .ewb-contact-info{display:flex;flex-direction:column;gap:20px}
#{{ uc_id }} .ewb-contact-info.horizontal{flex-direction:row;flex-wrap:wrap}
#{{ uc_id }} .ewb-contact-item{display:flex;gap:15px;align-items:flex-start}
#{{ uc_id }} .ewb-contact-icon{width:45px;height:45px;background:#f0f0f0;border-radius:50%;display:flex;align-items:center;justify-content:center;color:#2271b1;flex-shrink:0}
#{{ uc_id }} .ewb-contact-text{display:flex;flex-direction:column;gap:4px}
#{{ uc_id }} .ewb-contact-text strong{font-size:14px;color:#333}
#{{ uc_id }} .ewb-contact-text span,#{{ uc_id }} .ewb-contact-text a{font-size:14px;color:#666;text-decoration:none}
#{{ uc_id }} .ewb-contact-text a:hover{color:#2271b1}',
                'js' => '',
            ],
            'config' => [
                'controls' => [
                    ['type' => 'section', 'name' => 'content', 'label' => 'Contact Details', 'tab' => 'content', 'controls' => [
                        ['type' => 'textarea', 'name' => 'address', 'label' => 'Address', 'default' => '123 Main Street, Springfield'],
                        ['type' => 'text', 'name' => 'address_label', 'label' => 'Address Label', 'default' => 'Address'],
                        ['type' => 'text', 'name' => 'phone', 'label' => 'Phone', 'default' => '+1 555-0100'],
                        ['type' => 'text', 'name' => 'phone_label', 'label' => 'Phone Label', 'default' => 'Phone'],
                        ['type' => 'text', 'name' => 'email', 'label' => 'Email', 'default' => 'hello@example.com'],
                        ['type' => 'text', 'name' => 'email_label', 'label' => 'Email Label', 'default' => 'Email'],
                        ['type' => 'textarea', 'name' => 'hours', 'label' => 'Hours', 'default' => "Mon-Fri 9am-5pm\nSat 10am-2pm"],
                        ['type' => 'text', 'name' => 'hours_label', 'label' => 'Hours Label', 'default' => 'Hours'],
                    ]],
                    ['type' => 'section', 'name' => 'style', 'label' => 'Style', 'tab' => 'style', 'controls' => [
                        ['type' => 'select', 'name' => 'layout', 'label' => 'Layout', 'options' => ['vertical' => 'Vertical', 'horizontal' => 'Horizontal'], 'default' => 'vertical'],
                    ]],
                ],
                'data_source' => null,
            ],
            'is_active' => 1,
        ];
    }

    /**
     * Social Icons Widget
     */
    private function socialIcons(): array {
        return [
            'name' => 'social_icons',
            'title' => 'Social Icons',
            'icon' => 'eicon-social-icons',
            'templates' => [
                'html' => '<div class="ewb-social-icons {{ settings.style }}">
{% for item in settings.social %}
<a href="{{ item.url.url }}" class="ewb-social-icon {{ item.platform }}" target="_blank" rel="noopener" title="{{ item.label }}">
    <i class="fab fa-{{ item.platform }}"></i>
</a>
{% endfor %}
</div>',
                'css' => '#{{ uc_id }} .ewb-social-icons{display:flex;gap:12px;flex-wrap:wrap}
#{{ uc_id }} .ewb-social-icon{width:40px;height:40px;display:flex;align-items:center;justify-content:center;border-radius:50%;background:#f0f0f0;color:#333;text-decoration:none;transition:all .2s}
#{{ uc_id }} .ewb-social-icons.square .ewb-social-icon{border-radius:8px}
#{{ uc_id }} .ewb-social-icons.outline .ewb-social-icon{background:transparent;border:2px solid currentColor}
#{{ uc_id }} .ewb-social-icon:hover{transform:translateY(-3px)}
#{{ uc_id }} .ewb-social-icon.facebook:hover{background:#1877f2;color:#fff}
#{{ uc_id }} .ewb-social-icon.twitter:hover{background:#1da1f2;color:#fff}
#{{ uc_id }} .ewb-social-icon.instagram:hover{background:#e4405f;color:#fff}
#{{ uc_id }} .ewb-social-icon.linkedin:hover{background:#0a66c2;color:#fff}
#{{ uc_id }} .ewb-social-icon.youtube:hover{background:#ff0000;color:#fff}
#{{ uc_id }} .ewb-social-icon.tiktok:hover{background:#000;color:#fff}
#{{ uc_id }} .ewb-social-icon.pinterest:hover{background:#bd081c;color:#fff}
#{{ uc_id }} .ewb-social-icon.github:hover{background:#333;color:#fff}',
                'js' => '',
            ],
            'config' => [
                'controls' => [
                    ['type' => 'section', 'name' => 'social', 'label' => 'Social Links', 'tab' => 'content', 'controls' => [
                        ['type' => 'repeater', 'name' => 'social', 'label' => 'Links', 'title_field' => '{{{ platform }}}', 'default' => [
                                ['platform' => 'facebook', 'url' => ['url' => 'https://facebook.com'], 'label' => 'Facebook'],
                                ['platform' => 'linkedin', 'url' => ['url' => 'https://linkedin.com'], 'label' => 'LinkedIn'],
                            ], 'fields' => [
                            ['type' => 'select', 'name' => 'platform', 'label' => 'Platform', 'options' => ['facebook' => 'Facebook', 'twitter' => 'Twitter/X', 'instagram' => 'Instagram', 'linkedin' => 'LinkedIn', 'youtube' => 'YouTube', 'tiktok' => 'TikTok', 'pinterest' => 'Pinterest', 'github' => 'GitHub']],
                            ['type' => 'url', 'name' => 'url', 'label' => 'URL'],
                            ['type' => 'text', 'name' => 'label', 'label' => 'Label'],
                        ]],
                    ]],
                    ['type' => 'section', 'name' => 'style', 'label' => 'Style', 'tab' => 'style', 'controls' => [
                        ['type' => 'select', 'name' => 'style', 'label' => 'Style', 'options' => ['filled' => 'Filled', 'outline' => 'Outline', 'square' => 'Square'], 'default' => 'filled'],
                    ]],
                ],
                'data_source' => null,
            ],
            'is_active' => 1,
        ];
    }
}
