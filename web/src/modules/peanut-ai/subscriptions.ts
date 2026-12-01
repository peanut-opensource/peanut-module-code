import contributions from 'virtual:peanut-module-contributions';

export const SUBSCRIPTION_MODULE = 'peanut.ai-sub2api';
export const SUBSCRIPTION_ROUTE = 'peanut.ai-sub2api.index';

interface AddonState {
  installed: boolean;
  enabled: boolean;
}

export interface SubscriptionAddonContribution {
  subscriptionAddon?: {
    status: () => Promise<AddonState>;
    setEnabled: (enabled: boolean) => Promise<AddonState>;
  };
}

export const subscriptionAddon = (
  contributions.find((item) => item.moduleKey === SUBSCRIPTION_MODULE) as
    | SubscriptionAddonContribution
    | undefined
)?.subscriptionAddon;
