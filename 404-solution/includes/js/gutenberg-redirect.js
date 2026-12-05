/**
 * 404 Solution - Gutenberg post exclusion control
 *
 * Shows the exclusion control for published posts. Automatic redirects on
 * slug changes follow the global auto_slugs setting and need no editor UI.
 */
(function() {
    'use strict';

    var el = wp.element.createElement;
    var registerPlugin = wp.plugins.registerPlugin;
    // Use wp.editor.PluginPostStatusInfo (WP 6.6+) with fallback to wp.editPost for older versions
    var PluginPostStatusInfo = (wp.editor && wp.editor.PluginPostStatusInfo) || wp.editPost.PluginPostStatusInfo;
    var CheckboxControl = wp.components.CheckboxControl;
    var useSelect = wp.data.useSelect;
    var useDispatch = wp.data.useDispatch;

    var settings = window.abj404GutenbergRedirect || { i18n: {} };

    /**
     * Exclusion toggle component - always visible on published posts.
     * Allows excluding this post from 404 redirect suggestions.
     */
    function ABJ404ExclusionPanel() {
        var postData = useSelect(function(select) {
            var editor = select('core/editor');
            return {
                postStatus: editor.getEditedPostAttribute('status'),
                meta: editor.getEditedPostAttribute('meta') || {},
                isNewPost: editor.isEditedPostNew()
            };
        }, []);

        var editPost = useDispatch('core/editor').editPost;

        // Only show on published posts
        if (postData.postStatus !== 'publish' || postData.isNewPost) {
            return null;
        }

        var excludeValue = postData.meta._abj404_exclude;
        var isExcluded = excludeValue === '1';

        function onExclusionChange(newValue) {
            editPost({
                meta: { _abj404_exclude: newValue ? '1' : '' }
            });
        }

        return el(
            PluginPostStatusInfo,
            {
                className: 'abj404-exclusion-notice'
            },
            el('div', {
                style: {
                    width: '100%',
                    padding: '8px 0',
                    borderTop: '1px solid #ddd',
                    marginTop: '4px'
                }
            },
                el(CheckboxControl, {
                    label: settings.i18n.excludeLabel || 'Exclude from 404 redirect suggestions',
                    help: settings.i18n.excludeHelp || 'When checked, this post will not be suggested as a redirect target for 404 errors.',
                    checked: isExcluded,
                    onChange: onExclusionChange,
                    __nextHasNoMarginBottom: true
                })
            )
        );
    }

    registerPlugin('abj404-exclusion', {
        render: ABJ404ExclusionPanel,
        icon: null
    });

})();
