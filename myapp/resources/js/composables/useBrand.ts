import { usePage } from '@inertiajs/vue3';

export interface Brand {
    name: string;
    company: string;
    tagline: string;
    description: string;
    domain: string;
    url: string;
    supportEmail: string;
    footerCredit: string;
    signInUrl: string;
    sociamartEnabled: boolean;
}

// The brand comes from config/brand.php through the shared Inertia props: never type the product name in a component.
export function useBrand() {
    const page = usePage();

    // A proxy over the shared props, so `brand.name` works in templates and in script alike and follows page changes.
    return new Proxy({} as Brand, {
        get: (_, key) => (page.props.brand as Brand)[key as keyof Brand],
    });
}
