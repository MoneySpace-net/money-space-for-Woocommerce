<?php

if ( ! defined( 'ABSPATH' ) ) exit;

define('MONEYSPACE_DESCRIPTION', 'Integrates WooCommerce with MoneySpace Payment Gateway module. ');
define('MONEYSPACE_DESCRIPTION_QR', '
	QR Code PromptPay   คือ  วิธีการชำระเงินรูปแบบใหม่ เพิ่มความสะดวกสบายให้กับลูกค้า เพียงสแกน QR Code และชำระเงินค่าสินค้า  / บริการ  ด้วยแอพพลิเคชั่น Mobile Banking ของลูกค้า

ธนาคารที่ให้บริการชำระเงินผ่าน QR Payment บน Mobile Banking  คือ
- ธนาคารไทยพาณิชย์ (SCB)
- ธนาคารกสิกรไทย (KBANK)
- ธนาคารกรุงไทย (KTB)
- ธนาคารกรุงเทพ (BBL)
- ธนาคารกรุงศรีอยุธยา (BAY)
- ธนาคารทหารไทย (TMB)
- ธนาคารธนชาติ (TBANK)
- ธนาคารออมสิน (GSB)

เงื่อนไขการให้บริการชำระผ่าน QR Code PromptPay 

- เมื่อ QR Payment ถูกสร้างแล้ว ลูกค้าจะมีเวลา 15 (หรือ 45 นาที) ในการชำระเงิน
- ไม่สามารถชำระเงินค่าเปลี่ยนแปลงรายละเอียด สินค้า หรือ บริการอื่นๆ เพิ่มภายหลังด้วย QR Payment ได้
- ลูกค้าจะต้องเปิดบัญชีและสมัครบริการ Mobile Banking กับธนาคารที่ให้บริการ QR Payment แล้วเท่านั้น
- รองรับเฉพาะรายการสกลุเงินไทยบาท');
define('MONEYSPACE_TOTAL_PAYMENT_ORDER', 'ยอดสุทธิที่ต้องชำระ');
define('MONEYSPACE_VAT_PAYMENT_ORDER', 'ภาษีมูลค่าเพิ่ม');
define('MONEYSPACE_THANK_PAYMENT_ORDER_1', 'ขอบคุณที่เลือกใช้บริการผ่านมันนี่ สเปซ');
define('MONEYSPACE_THANK_PAYMENT_ORDER_2', 'Moneysp* แสดงบนใบแจ้งยอดบัญชีธนาคารของคุณในฐานะผู้รับเงิน');
define('MONEYSPACE_TRANSACTION_PAYMENT_ORDER', 'Transaction');
define('MONEYSPACE_NOTICE_CURRENCY', 'ชำระเงินเฉพาะสกุล THB เท่านั้น');
define('MONEYSPACE_NOTICE_CHECK_TRANSACTION', 'เกิดข้อผิดพลาดกรุณากดชำระเงินอีกครั้ง');
define('MONEYSPACE_NOTICE_ERROR_SETUP', 'ไม่สามารถชำระเงินได้ กรุณาตั้งค่าระบบใหม่อีกครั้ง');
define('MONEYSPACE_NOTICE_ERROR_PAYMENT', 'ไม่สามารถชำระเงินได้');
define('MONEYSPACE_NOTICE_ERROR_CONTINUE', 'การตั้งค่าของท่านไม่สามารถดำเนินการต่อได้ กรุณาตั้งค่าระบบใหม่อีกครั้ง');
define('MONEYSPACE_ORDER_PENDING', 'อยู่ระหว่างดำเนินการ');
define('MONEYSPACE_FORM_FIELD_HEADER_SETTING', 'ตั้งค่า');
define('MONEYSPACE_FORM_FIELD_ENABLE', 'เปิดใช้งาน / ปิดการใช้งาน');
define('MONEYSPACE_FORM_FIELD_ENABLE_LABEL', 'เปิดใช้งาน');
define('MONEYSPACE_FORM_FIELD_DESCRIPTION', 'รายละเอียด');
define('MONEYSPACE_FORM_FIELD_HEADER_SETTING_MS', 'Moneyspace');
define('MONEYSPACE_FORM_FIELD_MS_VAT', 'ภาษีมูลค่าเพิ่ม');
define('MONEYSPACE_FORM_FIELD_SET_ORDER_STATUS', 'เลือกสถานะเมื่อชำระเงินสำเร็จ');
define('MONEYSPACE_FORM_FIELD_TEMPLATE', 'เลือกรูปแบบ');
define('MONEYSPACE_FORM_FIELD_SET_QRNONE_TIMEOUT', 'ตั้งเวลาหมดอายุ');
define('MONEYSPACE_FORM_FIELD_ENABLE_AUTO_CHECK_QR', 'เปิดการเช็ค QR Code อัตโนมัติ');
define('MONEYSPACE_FORM_FIELD_HEADER_SETTING_UI', 'กรอกข้อมูลผู้ซื้อในรหัสการทำธุรกรรม');
define('MONEYSPACE_FORM_FIELD_MS_FIRSTNAME', 'ชื่อจริง');
define('MONEYSPACE_FORM_FIELD_MS_LASTNAME', 'นามสกุล');
define('MONEYSPACE_FORM_FIELD_MS_EMAIL', 'อีเมลล์เพื่อรับใบเสร็จจากทางร้าน');
define('MONEYSPACE_FORM_FIELD_MS_PHONE', 'เบอร์โทรศัพท์');
define('MONEYSPACE_FORM_FIELD_MS_ADDRESS', 'ที่อยู่');
define('MONEYSPACE_FORM_FIELD_MS_CUSTOMER', 'ลูกค้า');
define('MONEYSPACE_FORM_FIELD_MS_LABEL', 'กรอก');
define('MONEYSPACE_FORM_FIELD_KTC_ENABLE', 'KTC เปิดใช้งาน / ปิดการใช้งาน');
define('MONEYSPACE_FORM_FIELD_BAY_ENABLE', 'BAY เปิดใช้งาน / ปิดการใช้งาน');
define('MONEYSPACE_FORM_FIELD_FCY_ENABLE', 'FCY เปิดใช้งาน / ปิดการใช้งาน');
define('MONEYSPACE_FORM_FIELD_HEADER_SETTING_CHECK_CONNECTION', 'ทดสอบเชื่อมต่อ moneyspace gateway');

define('MONEYSPACE_YOUR_DOMAIN', 'โดเมนของท่าน');
define('MONEYSPACE_YOUR_WEBHOOK', 'Webhook ของท่าน');
define('MONEYSPACE_HEAD_DOMAIN_WEBHOOK', 'โดเมน และ Webhook ของท่าน');
define('MONEYSPACE_DOMAIN_WEBHOOK', 'กรุณานำ โดเมน และ Webhook ไปสร้าง secret_id , secret_key ที่เมนู Webhook ของ Money space หลังเข้าสู่ระบบ');

define('MONEYSPACE_PAYMENT_TYPE', 'ประเภทการชำระเงิน');
define('MONEYSPACE_TYPE_PAYMENT_CARD', 'ชำระเงินผ่านบัตรเครดิต');
define('MONEYSPACE_TYPE_PAYMENT_QR', '  คิวอาร์ โค้ด พร้อมเพย์');
define('MONEYSPACE_TYPE_PAYMENT_INSTALLMENT', 'ผ่อนชำระรายเดือน');

define('MONEYSPACE_SETTING_LINK', 'ตั้งค่า');

define('MONEYSPACE_FEE_HEADER', 'ผู้รับผิดชอบค่าธรรมเนียม');
define('MONEYSPACE_FEE_INCLUDE', 'ร้านค้ารับผิดชอบค่าธรรมเนียมบัตรเครดิต /เดบิต');
define('MONEYSPACE_FEE_EXCLUDE', 'ผู้ซื้อรับผิดชอบค่าธรรมเนียมบัตรเครดิต /เดบิต');

define('MONEYSPACE_MESSAGE2STORE_HEADER', 'กล่องข้อความถึงร้านค้า');
define('MONEYSPACE_MESSAGE2STORE', '(ไม่บังคับ) ฝากข้อความถึงผู้ขาย');
define('MONEYSPACE_MESSAGE', 'หมายเหตุ');

define('MONEYSPACE_STOCKSETTING_HEAD', 'ตั้งค่าตัดสต็อก');
define('MONEYSPACE_STOCKSETTING_ENABLE', 'เปิด');
define('MONEYSPACE_STOCKSETTING_DISABLE', 'ปิด');

define('MONEYSPACE_QR_SCAN', 'กรุณาชำระเงินด้วยการสแกน QR CODE ด้านล่างผ่าน MOBILE BANKING หลังจากสแกนให้รอสักครู่ด้วยครับ หรือ กดปุ่มยืนยันการชำระเงิน');
define('MONEYSPACE_QR_SCANSUCCESS', 'ชำระเงินเรียบร้อยแล้ว กำลังเปลี่ยนหน้าเว็บ...');
define('MONEYSPACE_QR_CONFIRM', 'ยืนยันการชำระเงิน');
define('MONEYSPACE_QR_NEWCREATE', 'สร้าง QR Code ใหม่');
define('MONEYSPACE_NOTICE_ERROR_LOAD_QR', 'ไม่สามารถโหลด QR CODE ได้');

define('MONEYSPACE_PAY_INS', 'ผ่อนชำระรายเดือน');
define('MONEYSPACE_PAY_QR', 'จ่ายบิลด้วยคิวอาร์โค้ด');

define('MONEYSPACE_INS_MESSAGE_WARNING', 'จำนวนยอดเงินต้อง 3,000.01 บาทขึ้นไปถึงจะทำการผ่อนชำระได้');

define('MONEYSPACE_ADMIN_SETTING_CC_DESC', 'รายละเอียดการจ่ายเครดิตการ์ด');
define('MONEYSPACE_ADMIN_SETTING_STATUS_AFTER_PAY', "สถานะหลังชำระเงิน <br>'Pending payment', <br>'Processing', <br>'On hold', <br>'Completed', <br>'Cancelled', <br>'Refunded', <br>'Failed'");

define('MONEYSPACE_MONTH', 'เดือน');
define('MONEYSPACE_YEAR', 'ปี');
define('MONEYSPACE_BAHT', 'บาท');
define('MONEYSPACE_INS', 'ผ่อน');

define('MONEYSPACE_CC_INS_TITLE', 'เลือกการผ่อนชำระ');
define('MONEYSPACE_CC_INS_MONTH', 'จำนวนเดือนผ่อนชำระ');

define('MONEYSPACE_CC_INS_KTC', 'บัตรเคทีซี');
define('MONEYSPACE_CC_INS_BAY', 'บัตรกรุงศรีฯ วีซ่า , บัตรเซ็นทรัล , บัตรเทสโก้โลตัส');
define('MONEYSPACE_CC_INS_FCY', 'บัตรกรุงศรีเฟิร์สช้อยส์ , บัตรโฮมโปร , บัตรเมกาโฮม');

define('MONEYSPACE_ORDER_STATUS_COMPLETED', 'ชำระเงินเรียบร้อยแล้ว');

define('MONEYSPACE_FORM_FIELD_AUTO_CHECK_QR_RESULT_TIME', 'ตั้งค่าเวลาเช็คผล QR Code อัตโนมัติ');
define('MONEYSPACE_FORM_FIELD_SECONDS', 'วินาที');

define('MONEYSPACE_DESCRIPTION_TMW', 'ชำระเงินผ่าน ทรูมันนี่ วอลเล็ท กรอกหมายเลขโทรศัพท์ที่ผูกกับทรูมันนี่ วอลเล็ท เพื่อรับ OTP และทำรายการชำระเงิน');
define('MONEYSPACE_TYPE_PAYMENT_TMW', 'ทรูมันนี่ วอลเล็ท');
define('MONEYSPACE_PAY_TMW', 'ทรูมันนี่ วอลเล็ท');
define('MONEYSPACE_TMW_PHONE_LABEL', 'หมายเลขโทรศัพท์ทรูมันนี่ วอลเล็ท');
define('MONEYSPACE_TMW_NOTICE_PHONE_INVALID', 'กรุณากรอกหมายเลขโทรศัพท์ทรูมันนี่ วอลเล็ท ให้ถูกต้อง (10 หลัก)');
define('MONEYSPACE_TMW_OTP_TITLE', 'ยืนยันการชำระเงินด้วยทรูมันนี่ วอลเล็ท');
define('MONEYSPACE_TMW_OTP_SENT', 'ส่งรหัส OTP ไปยังหมายเลขที่ผูกกับทรูมันนี่ วอลเล็ทแล้ว');
define('MONEYSPACE_TMW_OTP_SENT_TO', 'ส่งรหัส OTP ไปที่หมายเลข %s แล้ว');
define('MONEYSPACE_TMW_OTP_SENT_AT', 'ส่งรหัส OTP ล่าสุดเมื่อ %s น.');
define('MONEYSPACE_TMW_OTP_LABEL', 'รหัส OTP');
define('MONEYSPACE_TMW_OTP_CONFIRM', 'ยืนยันการชำระเงิน');
define('MONEYSPACE_TMW_OTP_RESEND', 'ขอรหัส OTP ใหม่');
define('MONEYSPACE_TMW_OTP_RESTART', 'เริ่มชำระเงินใหม่');
define('MONEYSPACE_TMW_OTP_EMPTY', 'กรุณากรอกรหัส OTP');
define('MONEYSPACE_TMW_OTP_INVALID_FORMAT', 'กรุณากรอกรหัส OTP ให้ถูกต้อง');
define('MONEYSPACE_TMW_OTP_INVALID', 'รหัส OTP ไม่ถูกต้อง');
define('MONEYSPACE_TMW_OTP_WRONG', 'รหัส OTP ไม่ถูกต้อง กรุณากด "ขอรหัส OTP ใหม่" แล้วกรอกรหัสใหม่ที่ได้รับ');
define('MONEYSPACE_TMW_OTP_RESENT', 'ส่งรหัส OTP ใหม่แล้ว');
define('MONEYSPACE_TMW_OTP_RESEND_FAILED', 'ส่งรหัส OTP ไม่สำเร็จ');
define('MONEYSPACE_TMW_OTP_RESEND_WAIT', 'กรุณารอ %d วินาทีก่อนขอรหัส OTP ใหม่');
define('MONEYSPACE_TMW_OTP_LIMIT', 'ขอรหัส OTP ครบจำนวนครั้งแล้ว กรุณาเริ่มชำระเงินใหม่');
define('MONEYSPACE_TMW_OTP_EXPIRED', 'รหัส OTP หมดอายุแล้ว กรุณาเริ่มชำระเงินใหม่');
define('MONEYSPACE_TMW_OTP_CONFIRMED', 'ชำระเงินสำเร็จ กำลังไปหน้าถัดไป...');
define('MONEYSPACE_TMW_OTP_NETWORK', 'เชื่อมต่อไม่สำเร็จ กรุณาลองใหม่อีกครั้ง');
define('MONEYSPACE_TMW_OTP_NOT_CONFIRMED', 'ไม่สามารถยืนยันการชำระเงินได้ กรุณาติดต่อร้านค้า');
define('MONEYSPACE_TMW_ALREADY_PAID', 'คำสั่งซื้อนี้ชำระเงินเรียบร้อยแล้ว');
define('MONEYSPACE_TMW_ORDER_CLOSED', 'คำสั่งซื้อนี้ไม่สามารถชำระเงินได้แล้ว');
define('MONEYSPACE_CANCEL_ORDER', 'ยกเลิกคำสั่งซื้อ');
define('MONEYSPACE_CANCEL_ORDER_CONFIRM', 'ต้องการยกเลิกคำสั่งซื้อนี้ใช่หรือไม่?');
define('MONEYSPACE_CANCEL_ORDER_FAILED', 'ไม่สามารถยกเลิกคำสั่งซื้อได้ในขณะนี้ กรุณาลองใหม่อีกครั้งหรือติดต่อร้านค้า');
define('MONEYSPACE_TMW_VIEW_ORDER', 'ดูคำสั่งซื้อ');
define('MONEYSPACE_TMW_CHECK_LATER', 'ยังตรวจสอบการชำระเงินครั้งก่อนไม่ได้ กรุณาโหลดหน้านี้ใหม่อีกครั้งในอีกสักครู่');

define('MONEYSPACE_GLOBAL_SETTINGS_DESC', 'Secret ID และ Secret Key ของท่านใช้ร่วมกันสำหรับทุกช่องทางการชำระเงินของ MoneySpace (บัตรเครดิต, QR PromptPay, ผ่อนชำระรายเดือน, ทรูมันนี่ วอลเล็ท) กรุณาตั้งค่าที่นี่เพียงครั้งเดียว');
define('MONEYSPACE_GLOBAL_SECRET_SHARED_DESC', 'ใช้ร่วมกันสำหรับทุกช่องทางการชำระเงินของ MoneySpace');
define('MONEYSPACE_GLOBAL_SETTINGS_LINK_NOTICE', 'Secret ID และ Secret Key ได้ย้ายไปยังแท็บ %1$sตั้งค่า MoneySpace%2$s ที่ใช้ร่วมกันสำหรับทุกช่องทางการชำระเงิน');
define('MONEYSPACE_GLOBAL_TEST_MODE_LABEL', 'เปิดใช้งานโหมดทดสอบ');
define('MONEYSPACE_GLOBAL_TEST_MODE_DESC', 'ใช้งานสภาพแวดล้อมทดสอบ (sandbox) ของ MoneySpace ปัจจุบันมีผลเฉพาะทรูมันนี่ วอลเล็ทเท่านั้น บัตรเครดิต, QR PromptPay และผ่อนชำระรายเดือน จะใช้งานระบบจริงเสมอ');