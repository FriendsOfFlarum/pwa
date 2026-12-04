/**
 * Runs a lazily loaded feature, logging a failed import or setup instead of rejecting unhandled.
 */
export default function loadOptional(load: () => Promise<{
    default: () => void;
}>): void;
