import template from './manatee-api-test-button.html.twig';

const { Component, Mixin } = Shopware;

Component.register('manatee-api-test-button', {
    template,

    mixins: [Mixin.getByName('notification')],

    data() {
        return {
            isLoading: false,
        };
    },

    methods: {
        async testConnection() {
            this.isLoading = true;

            try {
                const { httpClient } = Shopware.Application.getContainer('init');
                const route = this.$route || {};
                const query = route.query || {};
                const params = route.params || {};
                const salesChannelId = query.salesChannelId || params.salesChannelId || null;

                await httpClient.post(
                    '/_action/manatee/connection-test',
                    { salesChannelId }
                );

                this.createNotificationSuccess({
                    message: this.$tc('manatee-api-test.success'),
                });
            } catch {
                this.createNotificationError({
                    message: this.$tc('manatee-api-test.error'),
                });
            } finally {
                this.isLoading = false;
            }
        },
    },
});
