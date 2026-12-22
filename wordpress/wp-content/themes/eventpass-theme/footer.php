    </div><!-- #content -->

    <footer id="colophon" class="ep-site-footer">
        <div class="container">
            <div class="ep-footer-grid">
                <!-- Col 1: Brand & Bio -->
                <div class="ep-footer-col ep-footer-brand">
                    <a href="<?php echo esc_url(home_url('/')); ?>">
                        <img src="<?php echo esc_url(get_template_directory_uri() . '/assets/images/logo-white.png'); ?>" alt="EventPass Namibia - Every Event. One Pass.">
                    </a>
                    <p style="margin-top: 1rem; line-height: 1.6; font-size: 0.95rem; color: #94A3B8;">
                        <strong>Every Event. One Pass.</strong><br>
                        Discover exciting events, book tickets online and experience more of Namibia. From music festivals and sports to executive business conferences.
                    </p>
                    <div style="margin-top: 1rem; font-size: 0.85rem; color: #CBD5E1; line-height: 1.6;">
                        <div style="margin-bottom: 0.35rem;">📍 <strong>Operations Office:</strong> Mandume Ndemufayo Avenue, Windhoek</div>
                        <div>💬 <strong>WhatsApp:</strong> <a href="https://wa.me/264857183414" target="_blank" rel="noopener" style="color: var(--ep-teal); text-decoration: none; font-weight: 600;">+264 85 718 3414</a></div>
                    </div>
                    <div class="ep-footer-social" style="margin-top: 1.5rem; display: flex; gap: 1rem;">
                        <a href="https://facebook.com" target="_blank" rel="noopener" style="color: #94A3B8; font-size: 0.9rem;">Facebook</a>
                        <span style="color: rgba(255,255,255,0.2);">•</span>
                        <a href="https://instagram.com" target="_blank" rel="noopener" style="color: #94A3B8; font-size: 0.9rem;">Instagram</a>
                        <span style="color: rgba(255,255,255,0.2);">•</span>
                        <a href="https://tiktok.com" target="_blank" rel="noopener" style="color: #94A3B8; font-size: 0.9rem;">TikTok</a>
                        <span style="color: rgba(255,255,255,0.2);">•</span>
                        <a href="https://linkedin.com" target="_blank" rel="noopener" style="color: #94A3B8; font-size: 0.9rem;">LinkedIn</a>
                    </div>
                </div>

                <!-- Col 2: Quick Links -->
                <div class="ep-footer-col">
                    <h4 class="ep-footer-heading">Quick Links</h4>
                    <ul class="ep-footer-links">
                        <li><a href="<?php echo esc_url(home_url('/')); ?>">Home</a></li>
                        <li><a href="<?php echo esc_url(home_url('/explore-events')); ?>">Explore Events</a></li>
                        <li><a href="<?php echo esc_url(home_url('/categories')); ?>">Event Categories</a></li>
                        <li><a href="<?php echo esc_url(home_url('/about-us')); ?>">About Us</a></li>
                        <li><a href="<?php echo esc_url(home_url('/how-it-works')); ?>">How It Works</a></li>
                        <li><a href="<?php echo esc_url(home_url('/contact-us')); ?>">Contact Us</a></li>
                        <li><a href="<?php echo esc_url(home_url('/faqs')); ?>">FAQs</a></li>
                    </ul>
                </div>

                <!-- Col 3: For Organisers -->
                <div class="ep-footer-col">
                    <h4 class="ep-footer-heading">For Organisers</h4>
                    <ul class="ep-footer-links">
                        <?php $ftr_can_add = function_exists('eventpass_user_can_create_events') && eventpass_user_can_create_events(); ?>
                        <?php if ($ftr_can_add) : ?>
                            <li><a href="<?php echo esc_url(home_url('/organiser-dashboard')); ?>">Add Event / Organiser Dashboard</a></li>
                        <?php elseif (!is_user_logged_in()) : ?>
                            <li><a href="<?php echo esc_url(home_url('/organiser-registration')); ?>">Become an Organiser</a></li>
                        <?php endif; ?>
                        <?php if (function_exists('eventpass_user_can_access_scanner') && eventpass_user_can_access_scanner()) : ?>
                            <li><a href="<?php echo esc_url(home_url('/gate-scanner')); ?>">Ticket Scanner App</a></li>
                        <?php endif; ?>
                        <li><a href="<?php echo esc_url(home_url('/organiser-terms')); ?>">Organiser Agreement</a></li>
                    </ul>
                </div>

                <!-- Col 4: Legal & Compliance -->
                <div class="ep-footer-col">
                    <h4 class="ep-footer-heading">Legal & Policies</h4>
                    <ul class="ep-footer-links">
                        <li><a href="<?php echo esc_url(home_url('/terms-and-conditions')); ?>">Terms and Conditions</a></li>
                        <li><a href="<?php echo esc_url(home_url('/privacy-policy')); ?>">Privacy Policy</a></li>
                        <li><a href="<?php echo esc_url(home_url('/refund-and-cancellation')); ?>">Refund and Cancellation</a></li>
                        <li><a href="<?php echo esc_url(home_url('/organiser-terms')); ?>">Organiser Terms & Conditions</a></li>
                    </ul>
                    <div style="margin-top: 1.5rem; padding: 1rem; background: rgba(255,255,255,0.04); border-radius: 8px; border: 1px solid rgba(255,255,255,0.08);">
                        <span style="display: block; font-size: 0.75rem; text-transform: uppercase; color: var(--ep-teal); font-weight: 700; margin-bottom: 0.25rem;">Payment Security</span>
                        <p style="font-size: 0.8rem; color: #94A3B8; margin: 0 0 0.5rem;">Bank of Namibia NPS Certified Gateway.</p>
                        <div style="display: flex; gap: 0.4rem; align-items: center; flex-wrap: wrap;">
                            <span style="display: inline-flex; align-items: center; font-size: 0.7rem; font-weight: 800; background: #0B1B3D; color: #fff; padding: 2px 7px; border-radius: 4px; border: 1px solid rgba(255,255,255,0.2);">VISA</span>
                            <span style="display: inline-flex; align-items: center; gap: 3px; font-size: 0.7rem; font-weight: 800; background: #1A1A1A; color: #fff; padding: 2px 7px; border-radius: 4px; border: 1px solid rgba(255,255,255,0.2);">
                                <span style="color: #EB001B;">●</span><span style="color: #F79E1B; margin-left: -5px;">●</span> MASTERCARD
                            </span>
                            <span style="font-size: 0.72rem; color: #CBD5E1;">Accepted</span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Footer Bottom -->
            <div class="ep-footer-bottom">
                <p>&copy; <?php echo date('Y'); ?> EventPass Namibia. All Rights Reserved. Regulated under the laws of the Republic of Namibia.</p>
                <div style="display: flex; gap: 1.5rem; align-items: center;">
                    <span style="color: #64748B;">Targeted for Namibia & Southern Africa</span>
                    <a href="#page" style="color: var(--ep-teal); font-weight: 600;">Back to top &uarr;</a>
                </div>
            </div>
        </div>
    </footer>
</div><!-- #page -->

<script>
window.epEncodeWafSafeFields = function(form, fieldNames) {
    if (!form || !Array.isArray(fieldNames)) return;
    fieldNames.forEach(function(name) {
        var el = form.querySelector('[name="' + name + '"]');
        if (!el) return;
        var val = el.value || '';
        if (!val) return;
        var hidden = form.querySelector('input[name="' + name + '_b64"]');
        if (!hidden) {
            hidden = document.createElement('input');
            hidden.type = 'hidden';
            hidden.name = name + '_b64';
            form.appendChild(hidden);
        }
        hidden.value = btoa(unescape(encodeURIComponent(val)));
        el.value = '';
    });
};
</script>
<?php wp_footer(); ?>
</body>
</html>
