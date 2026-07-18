import { useState, useEffect, useCallback, Component } from '@wordpress/element';
import { debugError } from '../utils/debug';

// Error Boundary Component
class ErrorBoundary extends Component {
    constructor(props) {
        super(props);
        this.state = { hasError: false, error: null };
    }

    static getDerivedStateFromError(error) {
        return { hasError: true, error };
    }

    componentDidCatch(error, errorInfo) {
        debugError('TmwPaymentForm Error Boundary Caught:', {
            error: error,
            errorMessage: error.message,
            errorInfo: errorInfo,
        });
    }

    render() {
        if (this.state.hasError) {
            return <div>Something went wrong with the TrueMoney Wallet form. Please refresh the page.</div>;
        }
        return this.props.children;
    }
}

const isValidPhone = (phone) => /^[0-9]{10}$/.test(phone || '');

const TmwPaymentForm = (props) => {
    try {
        if (!props) {
            return <div>Loading payment options...</div>;
        }

        const { i18n = {}, eventRegistration } = props;
        const [phone, setPhone] = useState('');
        const [touched, setTouched] = useState(false);

        let onPaymentSetup, onCheckoutValidation;
        try {
            ({
                onPaymentSetup = () => {},
                onCheckoutValidation = () => {},
            } = eventRegistration || {});
        } catch (destructuringError) {
            onPaymentSetup = () => {};
            onCheckoutValidation = () => {};
        }

        const handleChange = useCallback((event) => {
            const value = (event.target.value || '').replace(/\D/g, '').slice(0, 10);
            setPhone(value);
            setTouched(true);
        }, []);

        useEffect(() => {
            try {
                if (!onCheckoutValidation || typeof onCheckoutValidation !== 'function') {
                    return;
                }

                const unsubscribe = onCheckoutValidation(() => {
                    const radioElement = document.getElementById('radio-control-wc-payment-method-options-moneyspace_tmw');
                    const isTmwSelected = radioElement ? radioElement.checked : false;

                    if (!isTmwSelected) {
                        return true;
                    }

                    if (!isValidPhone(phone)) {
                        return {
                            errorMessage: i18n.MONEYSPACE_TMW_NOTICE_PHONE_INVALID
                                || 'Please enter a valid 10-digit TrueMoney Wallet phone number',
                        };
                    }

                    return true;
                });

                return unsubscribe;
            } catch (validateError) {
                debugError('Error in TMW useCheckoutValidation:', validateError);
                return () => {};
            }
        }, [phone, onCheckoutValidation, i18n]);

        useEffect(() => {
            try {
                if (!onPaymentSetup || typeof onPaymentSetup !== 'function') {
                    return;
                }

                const unsubscribe = onPaymentSetup(() => {
                    if (!isValidPhone(phone)) {
                        return {
                            type: 'error',
                            message: i18n.MONEYSPACE_TMW_NOTICE_PHONE_INVALID
                                || 'Please enter a valid 10-digit TrueMoney Wallet phone number',
                        };
                    }

                    const paymentMethodData = {
                        moneyspace_tmw_phone: phone,
                    };

                    return {
                        type: 'success',
                        meta: { paymentMethodData },
                        paymentMethodData,
                    };
                });

                return unsubscribe;
            } catch (processError) {
                debugError('Error in TMW useProcessPayment:', processError);
                return () => {};
            }
        }, [phone, onPaymentSetup, i18n]);

        const showError = touched && !isValidPhone(phone);

        return (
            <div className="wc-block-components-tmw-payment-form">
                <label htmlFor="moneyspace_tmw_phone">
                    {i18n.MONEYSPACE_TMW_PHONE_LABEL || 'TrueMoney Wallet phone number'}
                </label>
                <input
                    type="tel"
                    id="moneyspace_tmw_phone"
                    name="moneyspace_tmw_phone"
                    className="wc-block-components-text-input"
                    maxLength={10}
                    placeholder="0812345678"
                    value={phone}
                    onChange={handleChange}
                    onBlur={() => setTouched(true)}
                />
                {showError && (
                    <div className="wc-block-components-validation-error">
                        <span>
                            {i18n.MONEYSPACE_TMW_NOTICE_PHONE_INVALID
                                || 'Please enter a valid 10-digit TrueMoney Wallet phone number'}
                        </span>
                    </div>
                )}
            </div>
        );
    } catch (error) {
        debugError('TmwPaymentForm Runtime Error:', {
            error: error,
            errorMessage: error.message,
            props: props,
        });
        return <div>Error loading TrueMoney Wallet form. Please refresh the page.</div>;
    }
};

const TmwPaymentFormWithErrorBoundary = (props) => (
    <ErrorBoundary>
        <TmwPaymentForm {...props} />
    </ErrorBoundary>
);

export default TmwPaymentFormWithErrorBoundary;
