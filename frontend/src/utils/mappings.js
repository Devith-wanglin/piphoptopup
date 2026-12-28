import kmAdmin from '../locales/kmAdmin';

export const MAPPING_STATES = ['unverified', 'verified', 'disabled'];

const VARIANTS = { unverified: 'warning', verified: 'success', disabled: 'secondary' };

export const getMappingState = (state) => ({
  label: kmAdmin.suppliers.states[state] ?? state,
  variant: VARIANTS[state] ?? 'secondary',
});
