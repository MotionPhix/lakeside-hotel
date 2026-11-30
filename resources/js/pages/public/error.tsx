import { Head, Link } from '@inertiajs/react';
import { Section } from '@/components/public/section';
import { Button } from '@/components/ui/button';

/**
 * What a guest sees instead of Laravel's stock error page.
 *
 * Two of these are worth writing properly rather than generically. A 404 is an
 * old link - a wedding invitation from last year, a room that was renamed - and
 * the guest needs to know the rest of the site is still there. A 419 is worse:
 * the booking form was open longer than the session lived (two hours), so the
 * submit arrives with a stale token. Nothing was charged and nothing was lost,
 * and the only useful thing to say is "again, please" with the form one click
 * away - not "Page Expired" on a white page.
 */
export default function PublicError({ status }: { status: number }) {
    const copy = {
        404: {
            title: 'This page has drifted off the map',
            body: 'The link may be an old one, or the page may have moved. Everything else is where you left it.',
            action: { label: 'Back to the homepage', href: '/' },
            secondary: { label: 'See the rooms', href: '/rooms' },
        },
        419: {
            title: 'This form timed out',
            body: 'Nothing was sent and nothing was charged. The page had been open for a while — fill it in again and it will go through.',
            action: { label: 'Start the booking again', href: '/booking' },
            secondary: { label: 'Back to the homepage', href: '/' },
        },
        500: {
            title: 'Something went wrong at our end',
            body: 'We have been told, and someone is looking at it. The booking desk can still take your reservation by phone.',
            action: { label: 'Back to the homepage', href: '/' },
            secondary: { label: 'Contact the hotel', href: '/contact' },
        },
    }[status] ?? {
        title: 'Something went wrong at our end',
        body: 'We have been told about it. The booking desk can help in the meantime.',
        action: { label: 'Back to the homepage', href: '/' },
        secondary: { label: 'See the rooms', href: '/rooms' },
    };

    return (
        <>
            <Head title={status === 404 ? 'Page not found' : 'Something went wrong'} />

            <Section spacing="loose" tone="sand">
                <p className="mb-3 text-xs font-semibold tracking-[0.2em] text-gold uppercase">
                    {status}
                </p>

                <h1 className="max-w-2xl font-display text-4xl leading-tight font-semibold text-balance text-navy sm:text-5xl">
                    {copy.title}
                </h1>

                <p className="mt-5 max-w-xl text-lg text-navy/70">{copy.body}</p>

                <div className="mt-8 flex flex-wrap gap-3">
                    <Button asChild size="lg">
                        <Link href={copy.action.href}>{copy.action.label}</Link>
                    </Button>

                    <Button asChild size="lg" variant="outline">
                        <Link href={copy.secondary.href}>{copy.secondary.label}</Link>
                    </Button>
                </div>
            </Section>
        </>
    );
}
