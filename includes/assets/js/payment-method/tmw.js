import { getSetting } from '@woocommerce/settings';
import { decodeEntities } from '@wordpress/html-entities';
import { registerPaymentMethod } from '@woocommerce/blocks-registry';
import { useMemo } from '@wordpress/element';
import TmwPaymentForm from '../components/TmwPaymentForm';
import PaymentMethodLabel from '../components/PaymentMethodLabel';
import './styles.scss';

const id = "moneyspace_tmw";

const settings = getSetting( `${id}_data`, {} );
const label = decodeEntities( settings.title || (settings.i18n && settings.i18n.MONEYSPACE_PAY_TMW) || 'TrueMoney Wallet' );

const Label = ( props ) => {
    return <PaymentMethodLabel
        components={ props.components }
        title={ label }
        icons={ settings.icons }
        id={ id }
    />
}

/**
 * Content component - receives WooCommerce Blocks checkout context
 * (billing data, eventRegistration, etc.)
 */
const Content = (props) => {
    const formProps = useMemo(() => ({
        i18n: settings.i18n,
        ...props,
    }), [props]);

    return <TmwPaymentForm {...formProps} />;
};

const Edit = () => {
    return decodeEntities( settings.description || '' );
};

const options = {
    name: id,
    label: <Label />,
    content: <Content />,
    edit: <Edit />,
    ariaLabel: label,
    paymentMethodId: id,
    canMakePayment: () => true,
    supports: {
        features: settings.supports,
    },
};

registerPaymentMethod( options );
