/**
 * Admin JavaScript for User ID Toolkit
 */
jQuery(document).ready(function($) {
    // Copy to clipboard functionality
    $(document).on('click', '.user-id-copy-btn', function(e) {
        e.preventDefault();
        var btn = $(this);
        var text = btn.data('clipboard-text');
        
        navigator.clipboard.writeText(text).then(function() {
            var icon = btn.find('.dashicons');
            icon.removeClass('dashicons-clipboard').addClass('dashicons-yes');
            
            // Create a temporary "Copied!" span
            var msg = $('<span style="color:#00a32a; font-size:12px; font-weight:600; margin-left:5px;">' + (userIdOpts.copiedMsg || 'Copied!') + '</span>');
            btn.after(msg);
            
            setTimeout(function() {
                icon.removeClass('dashicons-yes').addClass('dashicons-clipboard');
                msg.fadeOut(300, function() { $(this).remove(); });
            }, 2000);
        }).catch(function(err) {
            console.error('Failed to copy text: ', err);
        });
    });

    // Deep Search form validation
    $('#user-id-deep-search-form').on('submit', function(e) {
        var query = $('#user_search_query').val().trim();
        if (!query) {
            e.preventDefault();
            $('#user_search_query').focus();
        }
    });
});
